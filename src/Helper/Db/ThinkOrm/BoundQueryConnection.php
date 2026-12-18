<?php

declare(strict_types=1);

namespace RC\Helper\Db\ThinkOrm;

use RC\Helper\Db\CoroutineScope;
use RC\Helper\Db\PdoFailure;
use RC\Helper\Db\PostgresSql;
use RC\Helper\Db\SqlParameters;

/** Use the actual PDO's lexical modes and isolate failed coroutine sessions. */
trait BoundQueryConnection
{
    private array $rcBoundExecutions = [];

    /** Think calls isBreak before wrapping a statement or BEGIN error. Never replay a lost operation. */
    protected function isBreak($e): bool
    {
        if ($this->discardLostCoroutineConnection($e)) { return false; }
        return parent::isBreak($e);
    }

    private function discardLostCoroutineConnection(\Throwable $error): bool
    {
        if (!extension_loaded('swoole') || !PdoFailure::isDisconnect($error) || !($scope = CoroutineScope::current())) {
            return false;
        }
        // A retained connection may fail again after the same key has been replaced.
        $key = array_search($this, $scope->think, true);
        if ($key !== false) { unset($scope->think[$key]); }
        return true;
    }

    // Native COMMIT and ROLLBACK call PDO directly without the isBreak hook.
    public function commit(): void
    {
        try { parent::commit(); }
        catch (\PDOException|\ErrorException $error) {
            $this->discardLostCoroutineConnection($error);
            throw $error;
        }
    }

    public function rollback(): void
    {
        try { parent::rollback(); }
        catch (\PDOException|\ErrorException $error) {
            $this->discardLostCoroutineConnection($error);
            throw $error;
        }
    }

    /** Ordinary SQL keeps the native fast path; only owned subqueries or PostgreSQL CR comments need adaptation. */
    public function getPDOStatement(string $sql, array $bind = [], bool $master = false, bool $procedure = false): \PDOStatement
    {
        $original = isset($bind[BoundSubqueries::BINDING_KEY]) ? [$sql, $bind] : null;
        $active = $this->rcBoundExecutions ? $this->rcBoundExecutions[array_key_last($this->rcBoundExecutions)] : null;
        if ($original === null && $active !== null && $sql === $active['sql'] && $bind === $active['bind']) {
            // Native reconnect re-enters with compiled SQL. Recompile the original scope if the new session changed modes.
            $original = $active['original'];
        }
        $postgres = static::RC_BOUND_DIALECT === 'pgsql';
        if ($original === null && (!$postgres || !str_contains($sql, "\r") || !str_contains($sql, '--'))) {
            return parent::getPDOStatement($sql, $bind, $master, $procedure);
        }
        $this->queryStr = $sql;
        $this->bind = $bind;
        try {
            $this->initConnect($this->readMaster ?: $master);
            if ($original !== null) {
                [$sourceSql, $sourceBind] = $original;
                $flags = BoundSubqueries::needsEscapeMode($sourceSql, $sourceBind)
                    ? SqlParameters::escapeMode($this->linkID, static::RC_BOUND_DIALECT) : [null, null];
                [$sql, $bind] = BoundSubqueries::expand($sourceSql, $sourceBind, static::RC_BOUND_DIALECT, ...$flags);
            }
            if ($postgres) { $sql = PostgresSql::forPdo($sql, $this->linkID); }
        } catch (\PDOException $error) {
            // Metadata runs before the parent's try/catch; retain its exact opt-in retry/transaction boundary here too.
            if ($this->transTimes > 0) {
                if ($this->isBreak($error)) { $this->transTimes = 0; }
            } elseif ($this->reConnectTimes < 4 && $this->isBreak($error)) {
                $this->reConnectTimes++;
                [$retrySql, $retryBind] = $original ?? [$sql, $bind];
                return $this->close()->getPDOStatement($retrySql, $retryBind, $master, $procedure);
            }
            if (str_contains($error->getMessage(), '1062 Duplicate entry')) {
                throw new \think\db\exception\DuplicateException($error, $this->config, $this->getLastsql());
            }
            throw new \think\db\exception\PDOException($error, $this->config, $this->getLastsql());
        }
        if ($original === null) { return parent::getPDOStatement($sql, $bind, $master, $procedure); }
        $this->rcBoundExecutions[] = ['sql' => $sql, 'bind' => $bind, 'original' => $original];
        try { return parent::getPDOStatement($sql, $bind, $master, $procedure); }
        finally { array_pop($this->rcBoundExecutions); }
    }

    /** Keep buildSql()/fetchSql()/getLastSql() as native diagnostic APIs, without opening a database connection. */
    public function getRealSql(string $sql, array $bind = []): string
    {
        if (!isset($bind[BoundSubqueries::BINDING_KEY])) { return parent::getRealSql($sql, $bind); }
        return BoundSubqueries::diagnostic($sql, $bind,
            fn (string $text, array $values): string => parent::getRealSql($text, $values));
    }
}
