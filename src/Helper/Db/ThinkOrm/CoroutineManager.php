<?php

declare(strict_types=1);

namespace RC\Helper\Db\ThinkOrm;

use RC\Helper\Db\CoroutineScope;

/** The native model maker and facade both resolve through this manager. */
final class CoroutineManager extends \think\DbManager
{
    protected $instance = [] {
        &get {
            $scope = CoroutineScope::current();
            if ($scope) { return $scope->think; }
            return $this->instance;
        }
    }

    protected function createConnection(string|array $config): \think\db\ConnectionInterface
    {
        if (is_string($config)) { $config = $this->getConnectionConfig($config); }
        if (!empty($config['params'][\PDO::ATTR_PERSISTENT]) && CoroutineScope::current()) {
            throw new \InvalidArgumentException('Swoole coroutines require non-persistent ThinkORM connections.');
        }
        return parent::createConnection($config);
    }
}
