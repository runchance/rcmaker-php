<?php

declare(strict_types=1);

namespace RC\Helper\Db;

use RC\Config;
use RC\Helper\Db;
use RC\Helper\Db\Laravel\TransactionsManager;
use Swoole\Coroutine;

/** A connection belongs to its borrowing coroutine even before BEGIN. */
final class CoroutineScope
{
    private array $medoo = [];
    public array $think = [];
    public array $laravel = [];
    private ?TransactionsManager $transactions = null;

    public static function enabled(): bool
    {
        return IS_CLI && extension_loaded('swoole') && Config::get('app', 'cli_frame') === 'swoole';
    }

    public static function current(): ?self
    {
        if (!self::enabled() || !($context = Coroutine::getContext())) { return null; }
        if (!isset($context[self::class])) {
            // Also cover child coroutines and jobs without an HTTP request.
            Coroutine::defer(self::finish(...));
            $context[self::class] = new self();
        }
        return $context[self::class];
    }

    public function transactions(): TransactionsManager
    {
        return $this->transactions ??= new TransactionsManager();
    }

    /** SDB::startTrans can follow a native BEGIN on this same coroutine's connection. */
    public function owns(string $engine, object $connection): bool
    {
        if ($engine === 'think') { return in_array($connection, $this->think, true); }
        if ($engine === 'laravel') { return in_array($connection, $this->laravel, true); }
        foreach ($this->medoo as $group) {
            if (in_array($connection, $group, true)) { return true; }
        }
        return false;
    }

    public function medoo(string $class, array $config, string $type, string $key): object
    {
        if (isset($this->medoo[$type][$key])) { return $this->medoo[$type][$key]; }
        if (isset($config['pdo']) || !empty($config['option'][\PDO::ATTR_PERSISTENT])) {
            throw new \InvalidArgumentException('Swoole coroutines require independent, non-persistent Medoo connections.');
        }
        $connection = new $class($config);
        if ($connection instanceof Medoo\Medoo && $type !== 'sqlite') {
            $owner = \WeakReference::create($this);
            $connection->onRcmakerDisconnect(static function ($failed) use ($owner, $type, $key): void {
                $scope = $owner->get();
                if (($scope->medoo[$type][$key] ?? null) === $failed) { unset($scope->medoo[$type][$key]); }
            });
        }
        return $this->medoo[$type][$key] = $connection;
    }

    public static function finish(): void
    {
        $context = Coroutine::getContext();
        $scope = $context[self::class] ?? null;
        if (!$scope || (!$scope->think && !$scope->laravel && !$scope->medoo && !$scope->transactions)) { return; }
        try {
            $entries = [];
            foreach ($scope->medoo as $group) {
                foreach ($group as $connection) { $entries[] = ['medoo', $connection, null]; }
            }
            foreach ($scope->think as $connection) { $entries[] = ['think', $connection, null]; }
            foreach ($scope->laravel as $connection) { $entries[] = ['laravel', $connection, null]; }
            Db::releaseRequestConnections($entries);
            // ORM builders can form cycles. Release their sockets without waiting for PHP's GC.
            foreach ($scope->think as $connection) {
                try { $connection->close(); }
                catch (\Throwable $error) { error_log('[db] ThinkORM close failed: ' . $error->getMessage()); }
            }
            foreach ($scope->laravel as $connection) {
                try { $connection->disconnect(); }
                catch (\Throwable $error) { error_log('[db] Laravel disconnect failed: ' . $error->getMessage()); }
            }
        } finally {
            // A keep-alive coroutine may handle another request before its single defer runs.
            $scope->medoo = $scope->think = $scope->laravel = [];
            $scope->transactions = null;
        }
    }
}
