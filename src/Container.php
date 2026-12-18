<?php
namespace RC;
class Container{
     /**
     * @var array
     */
    protected static $_inst = [];

    /**
     * @param string $name
     * @return mixed
     * @throws \Exception
     */
    public static function get($name)
    {
        if (!isset(self::$_inst[$name])) {
            if (!class_exists($name)) {
                throw new \Exception("Class '$name' not found");
            }
            self::$_inst[$name] = new $name();
        }
        return self::$_inst[$name];
    }

    /**
     * @param string $name
     * @return bool
     */
    public static function has($name)
    {
        return \array_key_exists($name, self::$_inst);
    }

    /**
     * @param $name
     * @param array $constructor
     * @return mixed
     * @throws \Exception
     */
    public static function make($name, array $constructor = [])
    {
        if (!class_exists($name)) {
            throw new \Exception("Class '$name' not found");
        }
        return new $name(... array_values($constructor));
    }

    /** Do not send arbitrary URL segments to Composer's process-lifetime missingClasses cache. */
    public static function loadController(string $file, string $name): bool
    {
        if (is_file($file)) {
            return class_exists($name) || self::loadClass($file, $name);
        }
        // Only conventional path misses reach this branch. Preserve SPL order and Composer's
        // own namespace/fallback rules, but discard its negative cache after this lookup.
        foreach (spl_autoload_functions() as $autoload) {
            if (is_array($autoload) && $autoload[0] instanceof \Composer\Autoload\ClassLoader
                && $autoload[1] === 'loadClass') {
                $loader = clone $autoload[0];
                // A clone still shares APCu with the registered loader.
                if ($loader->getApcuPrefix() !== null) { $loader->setApcuPrefix(null); }
                $loader->loadClass($name);
            } else {
                $autoload($name);
            }
            if (class_exists($name, false)) { return true; }
        }
        return false;
    }

    /** Validate on a route miss. Cache the factory, never an instance containing request data. */
    public static function controllerCallback(string $class, string $method): ?\Closure
    {
        if (!method_exists($class, '__call')
            && (!method_exists($class, $method) || !(new \ReflectionMethod($class, $method))->isPublic())) {
            return null;
        }
        return static fn($request, ...$args) => (new $class())->$method($request, ...$args);
    }

    /** Include each trusted class file once per process; never cache paths that do not exist. */
    public static function loadClass($class,$class_name){
        if (\class_exists($class_name,false)) {
            return true;
        }
        if(is_file($class)){
            require_once $class;
            if (\class_exists($class_name, false)) {
                return true;
            }
        }
        return false;
    }
}
?>
