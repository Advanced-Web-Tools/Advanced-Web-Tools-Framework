<?php

namespace dbms;

use dbms\interfaces\IConnectionConfiguration;

class AwtConnectionConfiguration implements IConnectionConfiguration
{
    public function connections(): array
    {
        if (!defined('DB_TYPE') && defined('CONFIG')) {
            $file = CONFIG . 'awt_db.php';
            if (is_file($file)) {
                require_once $file;
            }
        }

        $options = ['reuseFrameworkConnection' => true];
        $driver = defined('DB_TYPE') ? strtolower(DB_TYPE) : '';
        if ($driver !== '') {
            $options['driver'] = $driver;
        }
        if (defined('DB_NAME')) {
            if ($driver === 'sqlite') {
                $options['path'] = DB_NAME;
            } elseif ($driver !== '') {
                $options['database'] = DB_NAME;
                $options['host'] = defined('DB_HOSTNAME') ? DB_HOSTNAME : 'localhost';
                $options['username'] = defined('DB_USERNAME') ? DB_USERNAME : null;
                $options['password'] = defined('DB_PASSWORD') ? DB_PASSWORD : null;
            }
        }

        return ['default' => ['options' => $options]];
    }
}
