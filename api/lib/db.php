<?php
// One PDO connection for everything. Always use ? placeholders (NFR-08)

class DB
{
    private static $pdo = null;

    public static function pdo()
    {
        if (self::$pdo == null) {
            $host = Env::get('DB_HOST', '127.0.0.1');
            $port = Env::get('DB_PORT', '3306');
            $name = Env::get('DB_NAME', 'brigid_db');

            self::$pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
                Env::get('DB_USER', 'root'), Env::get('DB_PASS', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec("SET time_zone = '+08:00'");
        }
        return self::$pdo;
    }

    // First row or null
    public static function one($sql, $params = [])
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    public static function all($sql, $params = [])
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // For update/delete, returns how many rows changed
    public static function run($sql, $params = [])
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    // Returns the new id
    public static function insert($sql, $params = [])
    {
        self::run($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    // Everything inside $work saves together, if something throws nothing is saved
    public static function transaction($work)
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
