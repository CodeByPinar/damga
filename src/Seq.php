<?php
declare(strict_types=1);

namespace Damga;

/** Yıl bazlı, yarış koşuluna dayanıklı kod üreteci: AKS-2026-0001. */
final class Seq
{
    public static function next(string $prefix, int $pad = 4, ?int $year = null): string
    {
        $year ??= (int) date('Y');
        $own = !Db::pdo()->inTransaction();
        if ($own) {
            Db::pdo()->beginTransaction();
        }
        try {
            Db::exec('INSERT IGNORE INTO sequences (name, year, last) VALUES (?, ?, 0)', [$prefix, $year]);
            $last = (int) Db::value('SELECT last FROM sequences WHERE name = ? AND year = ? FOR UPDATE', [$prefix, $year]);
            Db::exec('UPDATE sequences SET last = ? WHERE name = ? AND year = ?', [$last + 1, $prefix, $year]);
            if ($own) {
                Db::pdo()->commit();
            }
        } catch (\Throwable $e) {
            if ($own && Db::pdo()->inTransaction()) {
                Db::pdo()->rollBack();
            }
            throw $e;
        }
        return sprintf('%s-%d-%0' . $pad . 'd', $prefix, $year, $last + 1);
    }
}
