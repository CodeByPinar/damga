<?php
declare(strict_types=1);

namespace Damga;

/**
 * Arşivin bütünlük denetimi. Her mühür için:
 *   - dosya yerinde mi (saklama süresiyle silinmiş olanlar hariç),
 *   - dosyanın SHA-256 özeti kayıtla aynı mı,
 *   - zincir: önceki_zincir bir önceki mührün zinciri mi ve zincir yeniden hesaplanınca tutuyor mu,
 *   - zaman damgası dosyası kayıtlı özetle aynı mı ve openssl ile doğrulanıyor mu,
 *   - dosya gün içindeki ara mühürlerdeki özetlerle başlıyor mu (Checkpoint).
 * Ara mühür kayıtlarının kendisi de (dosya, zincir, damga) denetlenir.
 */
final class Verifier
{
    public const PROBLEMS = [
        'missing' => 'Dosya yok',
        'hash'    => 'Dosya değişmiş',
        'chain'   => 'Zincir kopuk',
        'token'   => 'Damga dosyası yok ya da değişmiş',
        'stamp'   => 'Damga doğrulanamadı',
        'checkpoint' => 'Ara mühürle tutmuyor',
        'cp'      => 'Ara mühür kaydı bozuk',
    ];

    /** Web'den istenir; zamanlayıcı bir sonraki çalışmasında yapar. */
    public static function queue(?int $userId): int
    {
        $q = Db::value("SELECT id FROM verify_runs WHERE status IN ('queued','running') LIMIT 1");
        if ($q) {
            return (int) $q;
        }
        return Db::insert("INSERT INTO verify_runs (trigger_kind, requested_by) VALUES ('manual', ?)", [$userId]);
    }

    /** Sıradaki istekleri ve süresi gelen periyodik doğrulamayı çalıştırır. @return int çalıştırma sayısı */
    public static function runDue(): int
    {
        $days = max(1, (int) setting('verify_days', '7'));
        $last = Db::value("SELECT MAX(created_at) FROM verify_runs WHERE trigger_kind = 'schedule'");
        if ((!$last || strtotime((string) $last) < time() - $days * 86400 + 600)
            && !Db::value("SELECT 1 FROM verify_runs WHERE status IN ('queued','running')")
            && Db::value('SELECT 1 FROM seals LIMIT 1')) {
            Db::insert("INSERT INTO verify_runs (trigger_kind) VALUES ('schedule')");
        }
        $n = 0;
        foreach (Db::all("SELECT id FROM verify_runs WHERE status = 'queued' ORDER BY id") as $r) {
            self::run((int) $r['id']);
            $n++;
        }
        return $n;
    }

    /** @return int bulgu sayısı */
    public static function run(int $runId): int
    {
        Db::exec("UPDATE verify_runs SET status = 'running', started_at = NOW() WHERE id = ? AND status = 'queued'", [$runId]);
        $checked = 0;
        $failed = 0;
        $prevBySource = [];
        $rows = Db::all(
            'SELECT s.*, p.id AS purged, t.token_path, t.token_sha256, t.mode AS stamp_mode
               FROM seals s LEFT JOIN purges p ON p.seal_id = s.id LEFT JOIN stamps t ON t.seal_id = s.id
           ORDER BY s.source_id, s.id'
        );
        $canStamp = function_exists('proc_open');
        foreach ($rows as $s) {
            $found = [];
            $sid = (int) $s['source_id'];
            $expectPrev = $prevBySource[$sid] ?? Sealer::ZERO;
            $prevBySource[$sid] = $s['chain'];
            if ($s['prev_chain'] !== $expectPrev
                || $s['chain'] !== Sealer::chain($s['prev_chain'], $sid, $s['day'], (int) $s['part'], $s['sha256'])) {
                $found['chain'] = 'Önceki zincir ya da zincir değeri tutmuyor.';
            }
            if (!$s['purged']) {
                $checked++;
                $path = Store::archivePath($s['file_path']);
                if (!is_file($path)) {
                    $found['missing'] = $s['file_path'];
                } elseif (!hash_equals($s['sha256'], (string) hash_file('sha256', $path))) {
                    $found['hash'] = 'Kayıtlı: ' . short_hash($s['sha256']) . ', bulunan: ' . short_hash((string) hash_file('sha256', $path));
                }
                if (!isset($found['missing'])) {
                    try {
                        $cp = Checkpoint::verifySeal($s, $path);
                    } catch (\Throwable $e) {
                        $cp = [$e->getMessage()];
                    }
                    if ($cp) {
                        $found['checkpoint'] = implode('; ', array_slice($cp, 0, 5));
                    }
                }
                if ($s['token_path']) {
                    $tok = Store::archivePath($s['token_path']);
                    if (!is_file($tok) || !hash_equals($s['token_sha256'], (string) hash_file('sha256', $tok))) {
                        $found['token'] = $s['token_path'];
                    } elseif ($canStamp && !isset($found['missing'])) {
                        try {
                            Tsa::verify($s['sha256'], $tok, $s['stamp_mode']);
                        } catch (\Throwable $e) {
                            $found['stamp'] = $e->getMessage();
                        }
                    }
                }
            }
            foreach ($found as $problem => $detail) {
                Db::insert('INSERT INTO verify_failures (run_id, seal_id, problem, detail) VALUES (?, ?, ?, ?)',
                    [$runId, $s['id'], $problem, mb_substr((string) $detail, 0, 500)]);
            }
            $failed += $found ? 1 : 0;
        }
        foreach (Checkpoint::verifyAll() as $f) {
            Db::insert('INSERT INTO verify_failures (run_id, checkpoint_id, problem, detail) VALUES (?, ?, ?, ?)',
                [$runId, $f['id'], 'cp', mb_substr($f['detail'], 0, 500)]);
            $failed++;
        }
        Db::exec("UPDATE verify_runs SET status = 'done', finished_at = NOW(), checked = ?, failed = ? WHERE id = ?", [$checked, $failed, $runId]);
        if ($failed) {
            Notify::verifyFailed($runId, $failed);
        }
        return $failed;
    }

    public static function last(): ?array
    {
        return Db::one("SELECT * FROM verify_runs WHERE status = 'done' ORDER BY id DESC LIMIT 1");
    }
}
