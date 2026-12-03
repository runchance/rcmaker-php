"""Read-only, independent audit of macos-build-integration.php reports.

The production signer uses PHP. This verifier uses Python's standard library
and the Mach-O/CodeDirectory layout documented by Apple XNU and Go codesign.
Native execution is checked separately by macos-native-validation.php.
"""

import hashlib
import json
import mmap
import pathlib
import plistlib
import struct
import sys


def check(condition, message):
    if not condition:
        raise ValueError(message)


def audit(path, external=None, micro=False):
    external = external or {}
    with path.open("rb") as source, mmap.mmap(source.fileno(), 0, access=mmap.ACCESS_READ) as data:
        fat_kinds = {b"\xca\xfe\xba\xbe": (">", False), b"\xbe\xba\xfe\xca": ("<", False),
                     b"\xca\xfe\xba\xbf": (">", True), b"\xbf\xba\xfe\xca": ("<", True)}
        arches = []
        if data[:4] in fat_kinds:
            endian, wide = fat_kinds[data[:4]]
            count = struct.unpack_from(endian + "I", data, 4)[0]
            check(0 < count <= 32, "Invalid FAT architecture count")
            cursor = 8 + count * (32 if wide else 20)
            for index in range(count):
                values = struct.unpack_from(endian + ("IIQQII" if wide else "IIIII"), data, 8 + index * (32 if wide else 20))
                cpu, subtype, offset, size, align = values[:5]
                check(align <= 30 and offset % (1 << align) == 0, "Invalid FAT alignment")
                check(offset >= cursor and offset + size <= len(data), "FAT slice outside file")
                if cpu == 0x100000C:
                    check(offset % 16384 == 0, "ARM64 FAT slice is not 16 KiB aligned")
                arches.append(dict(cpu=cpu, subtype=subtype, offset=offset, size=size, align=align))
            for arch in sorted(arches, key=lambda item: item["offset"]):
                gap = arch["offset"] - cursor
                check(0 <= gap < (1 << arch["align"]),
                      "FAT padding is not minimal: gap=" + str(gap) + ", alignment=" + str(1 << arch["align"]))
                for position in range(cursor, arch["offset"], 65536):
                    check(not any(data[position:min(arch["offset"], position + 65536)]), "Nonzero FAT padding")
                arch["padding"] = gap
                cursor = arch["offset"] + arch["size"]
            check(cursor == len(data), "Unsigned trailing FAT overlay")
        else:
            arches.append(dict(offset=0, size=len(data)))

        results = []
        thin_kinds = {b"\xce\xfa\xed\xfe": ("<", False), b"\xcf\xfa\xed\xfe": ("<", True),
                      b"\xfe\xed\xfa\xce": (">", False), b"\xfe\xed\xfa\xcf": (">", True)}
        for arch in arches:
            base, length = arch["offset"], arch["size"]
            check(data[base:base + 4] in thin_kinds, "Unknown thin Mach-O magic")
            endian, wide = thin_kinds[data[base:base + 4]]
            cpu, subtype, filetype, count, command_bytes = struct.unpack_from(endian + "5I", data, base + 4)
            check(arch.get("cpu", cpu) == cpu and arch.get("subtype", subtype) == subtype, "FAT/thin CPU mismatch")
            position = base + (32 if wide else 28)
            command_end = position + command_bytes
            signature = None
            segments = {}
            for _ in range(count):
                kind, size = struct.unpack_from(endian + "II", data, position)
                check(size >= 8 and position + size <= command_end, "Invalid load command length")
                if kind == (0x19 if wide else 1):
                    name = data[position + 8:position + 24].rstrip(b"\0").decode("ascii")
                    values = struct.unpack_from(endian + ("4Q" if wide else "4I"), data, position + 24)
                    segments[name] = dict(zip(("vmaddr", "vmsize", "fileoff", "filesize"), values))
                if kind == 0x1D:
                    check(signature is None and size == 16, "Duplicate or malformed LC_CODE_SIGNATURE")
                    signature = struct.unpack_from(endian + "II", data, position + 8)
                position += size
            check(position == command_end and signature is not None, "Missing signature or inconsistent sizeofcmds")
            offset, size = signature
            check(offset + size == length, "Signature must terminate its architecture")
            linkedit = segments["__LINKEDIT"]
            check(linkedit["fileoff"] <= offset and offset + size <= linkedit["fileoff"] + linkedit["filesize"], "Signature outside __LINKEDIT")
            raw = data[base + offset:base + offset + size]
            magic, blob_length, blob_count = struct.unpack_from(">III", raw)
            check(magic == 0xFADE0CC0 and blob_length == size, "Invalid SuperBlob header")
            blobs = {}
            spans = []
            for index in range(blob_count):
                slot, blob_offset = struct.unpack_from(">II", raw, 12 + 8 * index)
                check(slot not in blobs and blob_offset >= 12 + 8 * blob_count, "Invalid SuperBlob index")
                _, blob_size = struct.unpack_from(">II", raw, blob_offset)
                check(blob_size >= 8 and blob_offset + blob_size <= size, "Blob exceeds signature")
                check(all(blob_offset + blob_size <= a or blob_offset >= b for a, b in spans), "Overlapping signature blobs")
                spans.append((blob_offset, blob_offset + blob_size))
                blobs[slot] = raw[blob_offset:blob_offset + blob_size]
            directory = blobs[0]
            fields = struct.unpack_from(">9I4B", directory)
            magic, cd_length, version, flags, hashes, identifier_offset, special_count, code_count, code_limit = fields[:9]
            hash_size, hash_type, platform, page_exponent = fields[9:]
            check(magic == 0xFADE0C02 and cd_length == len(directory) and version >= 0x20400, "Invalid CodeDirectory")
            check(flags & 2 and hash_size == 32 and hash_type == 2 and page_exponent == 12, "Unexpected ad-hoc/hash settings")
            check(code_limit == offset and code_count == (code_limit + 4095) // 4096, "Incorrect code limit/page count")
            check(hashes + code_count * 32 == len(directory), "CodeDirectory hash table length")
            check(88 <= identifier_offset < hashes - special_count * 32, "Identifier overlaps hash slots")
            identifier_end = directory.index(b"\0", identifier_offset)
            check(identifier_end < hashes - special_count * 32, "Unterminated identifier")
            for page in range(code_count):
                actual = hashlib.sha256(data[base + page * 4096:base + min(code_limit, (page + 1) * 4096)]).digest()
                check(actual == directory[hashes + 32 * page:hashes + 32 * (page + 1)], "Code page hash mismatch")
            for slot in range(1, special_count + 1):
                saved = directory[hashes - 32 * slot:hashes - 32 * (slot - 1)]
                if saved == bytes(32):
                    continue
                content = external.get(slot, blobs.get(slot))
                check(content is not None, "Missing external bytes for special slot " + str(slot))
                check(hashlib.sha256(content).digest() == saved, "Special slot hash mismatch " + str(slot))
            for slot in external:
                check(special_count >= slot and directory[hashes - 32 * slot:hashes - 32 * (slot - 1)] != bytes(32), "External special slot absent")
            results.append(dict(arch, cpu=cpu, subtype=subtype, code_limit=code_limit,
                                identifier=directory[identifier_offset:identifier_end].decode("utf-8"),
                                cdhash=hashlib.sha256(directory).digest()[:20].hex()))
        result = {"architectures": results}
        if micro:
            metadata = next(item for item in results if item["cpu"] == 7)
            start, limit = struct.unpack_from(">QQ", data, metadata["offset"] + 4096)
            final = max((item for item in results if item["cpu"] in (0x1000007, 0x100000C)), key=lambda item: item["offset"])
            check(final["offset"] < start < limit <= final["offset"] + final["code_limit"], "Micro payload outside signed range")
            ini = b""
            if data[start:start + 4] == b"\xfd\xf6\x69\xe6":
                ini_length = struct.unpack_from(">I", data, start + 4)[0]
                ini = data[start + 8:start + 8 + ini_length]
                start += 8 + ini_length
            payload = data[start:limit]
            check(payload[-4:] == b"GBMB" and struct.unpack_from("<I", payload, len(payload) - 8)[0] == 3, "Invalid PHAR footer")
            check(hashlib.sha256(payload[:-40]).digest() == payload[-40:-8], "PHAR digest mismatch")
            result.update(payload_sha256=hashlib.sha256(payload).hexdigest(), ini=ini.decode("utf-8"))
        return result


def audit_bundle(bundle, payload_hash):
    contents = bundle / "Contents"
    info = (contents / "Info.plist").read_bytes()
    resources = (contents / "_CodeSignature" / "CodeResources").read_bytes()
    executable = plistlib.loads(info)["CFBundleExecutable"]
    result = audit(contents / "MacOS" / executable, {1: info, 3: resources}, micro=True)
    check(result["payload_sha256"] == payload_hash, "Bundle signing changed payload")
    manifest = plistlib.loads(resources)
    check(isinstance(manifest["files"], dict) and isinstance(manifest["files2"], dict), "Resource tables must be dictionaries")
    nested = {}
    for relative, entry in manifest["files2"].items():
        path = contents / relative
        if "hash2" in entry:
            check(hashlib.sha256(path.read_bytes()).digest() == entry["hash2"], "Resource hash mismatch " + relative)
        if "cdhash" in entry:
            child = audit_bundle(path, payload_hash) if path.is_dir() else audit(path)
            hashes = [bytes.fromhex(arch["cdhash"]) for arch in child["architectures"]]
            check(entry["cdhash"] in hashes, "Nested component cdhash mismatch " + relative)
            for value in hashes:
                check('cdhash H"' + value.hex() + '"' in entry["requirement"], "Nested designated requirement omits an architecture")
            nested[relative] = child
    if nested:
        result["nested"] = nested
    return result


def main():
    report_path = pathlib.Path(sys.argv[1]).resolve()
    report = json.loads(report_path.read_text(encoding="utf-8"))
    results = {}
    for name, expected in report["outputs"].items():
        directory = report_path.parent / "results" / name
        result = audit(directory / "rcmaker.bin", micro=True)
        check(result["payload_sha256"] == expected["payload_sha256"], "Payload differs from build report")
        check(result["ini"] == "memory_limit=160M", "INI differs from fixture")
        bundle = directory / "rcmaker-desktop.app"
        if bundle.is_dir():
            result["bundle"] = audit_bundle(bundle, expected["payload_sha256"])
        results[name] = result
    print(json.dumps({"status": "independent_binary_audit_passed", "report": str(report_path),
                      "native_macos_execution": "not_run", "audits": results}, indent=2))


if __name__ == "__main__":
    main()
