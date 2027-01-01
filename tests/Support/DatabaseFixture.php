<?php
declare(strict_types=1);

namespace Tests;

use PDO;

trait DatabaseFixture
{
    private function databaseFixture(string $driver): array
    {
        $name = 'Tools';
        $host = '127.0.0.1';
        $suffix = bin2hex(random_bytes(5));
        if (!in_array($driver==='mariadb'?'mysql':$driver,PDO::getAvailableDrivers(),true)) self::markTestSkipped('Requires a matching PDO driver.');
        if ($driver==='sqlite') {
            $path = 'tools.sqlite';
            $db = new PDO('sqlite:' . $this->workspace . '/' . $path);
            $db->exec('CREATE TABLE marker(id INTEGER PRIMARY KEY)');
            $profile = compact('name','driver','path');
        } elseif ($driver==='pgsql') {
            if (!$port = getenv('FM_DATABASE_PG_TEST_PORT')) self::markTestSkipped('Requires a PostgreSQL fixture.');
            $password = getenv('FM_DATABASE_PG_TEST_PASSWORD');
            $namespace = 'tools_' . $suffix;
            $user = 'fm_fixture';
            $schema = 'postgres';
            $db = new PDO("pgsql:host=$host;port=$port;dbname=$schema",$user,$password);
            $db->exec("CREATE SCHEMA $namespace; SET search_path TO $namespace");
            $profile = compact('driver','name','user','password','port','namespace','schema','host');
        } else {
            $ports = explode(',',(string)getenv('FM_DATABASE_WRITE_TEST_PORTS'));
            $port = $driver==='mysql' ? getenv('FM_DATABASE_EXTRA_MYSQL_PORT') : $ports[0];
            if (!$port) self::markTestSkipped('Requires a disposable row_fixture.');
            $user = 'fixture_writer';
            $password = 'fixture-pass';
            $schema = 'row_fixture';
            $db = new PDO("mysql:host=$host;port=$port;dbname=$schema",$user,$password);
            $profile = compact('name','driver','user','password','port','schema','host');
        }
        $cleanup = static function (string $child, string $parent) use ($db,$driver,$profile) {
            if ($driver==='pgsql') $db->exec('DROP SCHEMA ' . $profile['namespace'] . ' CASCADE');
            elseif ($driver!=='sqlite') $db->exec("DROP TABLE IF EXISTS $child,$parent");
        };
        return [$db,$profile,$suffix,$cleanup];
    }
}
