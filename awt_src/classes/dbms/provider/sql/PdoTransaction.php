<?php
namespace dbms\provider\sql;

use PDO;
use WeakMap;

final class PdoTransaction
{
    /** @var WeakMap<PDO, array>|null */
    private static ?WeakMap $transactionFrames = null;

    public static function run(PDO $pdo, callable $callback): mixed
    {
        self::$transactionFrames ??= new WeakMap();
        $frames = self::$transactionFrames[$pdo] ?? [];
        $depth = count($frames);
        if ($depth === 0 && $pdo->inTransaction()) {
            throw new \LogicException('A transaction is already active outside the provider.');
        }
        $savepoint = 'awt_transaction_' . $depth;
        if ($depth === 0) $pdo->beginTransaction();
        else $pdo->exec('SAVEPOINT ' . $savepoint);
        $frames[] = [];
        self::$transactionFrames[$pdo] = $frames;
        try {
            $result = $callback();
            if ($depth === 0) $pdo->commit();
            else $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                if ($depth === 0) $pdo->rollBack();
                else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            }
            $frames = self::$transactionFrames[$pdo];
            array_pop($frames);
            self::$transactionFrames[$pdo] = $frames;
            throw $e;
        }
        $frames = self::$transactionFrames[$pdo];
        $callbacks = array_pop($frames);
        if ($depth > 0) $frames[$depth - 1] = [...$frames[$depth - 1], ...$callbacks];
        self::$transactionFrames[$pdo] = $frames;
        // Callback failures happen after commit and must never trigger rollback.
        $failure = null;
        if ($depth === 0) foreach ($callbacks as $afterCommit) {
            try { $afterCommit(); } catch (\Throwable $e) { $failure ??= $e; }
        }
        if ($failure !== null) throw $failure;
        return $result;
    }

    public static function afterCommit(PDO $pdo, callable $callback): void
    {
        $frames = self::$transactionFrames[$pdo] ?? [];
        if ($frames === []) { $callback(); return; }
        $frames[count($frames) - 1][] = $callback;
        self::$transactionFrames[$pdo] = $frames;
    }
}
