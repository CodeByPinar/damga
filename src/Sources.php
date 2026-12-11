<?php
declare(strict_types=1);

namespace Damga;

final class Sources
{
    public const KINDS = [
        'firewall' => 'Güvenlik duvarı',
        'dhcp'     => 'DHCP sunucusu',
        'hotspot'  => 'Hotspot / misafir ağı',
        'other'    => 'Diğer',
    ];

    public static function all(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT src.*, (SELECT MAX(day) FROM seals WHERE source_id = src.id) AS last_day,
                    (SELECT COUNT(*) FROM seals WHERE source_id = src.id) AS seal_n
               FROM sources src' . ($activeOnly ? ' WHERE src.is_active = 1' : '') . '
           ORDER BY src.is_active DESC, src.auto_registered, src.name'
        );
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM sources WHERE id = ?', [$id]);
    }

    public static function save(array $in, ?int $id = null): int
    {
        $host = trim((string) ($in['host'] ?? ''));
        $name = trim(mb_substr((string) ($in['name'] ?? ''), 0, 120));
        $kind = (string) ($in['kind'] ?? 'other');
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            throw new \DomainException('Cihazın IP adresini yazın (syslog bu adresten gelir).');
        }
        if ($name === '') {
            throw new \DomainException('Kaynağa bir ad verin.');
        }
        if (!isset(self::KINDS[$kind])) {
            throw new \DomainException('Kaynak türünü seçin.');
        }
        $vals = [$host, $name, $kind, str_or_null($in['site'] ?? '', 120), str_or_null($in['note'] ?? '', 500),
            ($in['is_active'] ?? '1') === '1' ? 1 : 0];
        if ($id === null) {
            if (Db::value('SELECT 1 FROM sources WHERE host = ?', [$host])) {
                throw new \DomainException("$host için zaten bir kaynak var.");
            }
            $id = Db::insert('INSERT INTO sources (host, name, kind, site, note, is_active) VALUES (?, ?, ?, ?, ?, ?)', $vals);
            Audit::log('source.create', 'source', (string) $id, ['host' => $host, 'name' => $name]);
        } else {
            Db::exec('UPDATE sources SET host = ?, name = ?, kind = ?, site = ?, note = ?, is_active = ?, auto_registered = 0 WHERE id = ?',
                [...$vals, $id]);
            Audit::log('source.update', 'source', (string) $id, ['host' => $host, 'name' => $name, 'active' => $vals[5]]);
        }
        return $id;
    }

    /**
     * Son $days günün durumu: gün → sealed | unstamped | none | failed | purged | today.
     * @return array<string,string>
     */
    public static function calendar(int $sourceId, int $days = 30, ?string $today = null): array
    {
        $today ??= Sealer::today();
        $from = (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $rows = Db::all(
            'SELECT s.day, MAX(t.id IS NULL) AS unstamped, MAX(p.id IS NOT NULL) AS purged,
                    MAX(EXISTS (SELECT 1 FROM verify_failures f WHERE f.seal_id = s.id
                                 AND f.run_id = (SELECT MAX(id) FROM verify_runs WHERE status = \'done\'))) AS failed
               FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
              WHERE s.source_id = ? AND s.day BETWEEN ? AND ? GROUP BY s.day',
            [$sourceId, $from, $today]
        );
        $map = [];
        foreach ($rows as $r) {
            $map[$r['day']] = $r['failed'] ? 'failed' : ($r['purged'] ? 'purged' : ($r['unstamped'] ? 'unstamped' : 'sealed'));
        }
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            $out[$k] = $map[$k] ?? ($k === $today ? 'today' : 'none');
        }
        return $out;
    }

    public const DAY_LABELS = [
        'sealed'    => 'Mühürlü ve damgalı',
        'unstamped' => 'Mühürlü, damga bekliyor',
        'failed'    => 'Doğrulamada sorun',
        'purged'    => 'Saklama süresi doldu, silindi',
        'none'      => 'Kayıt yok',
        'today'     => 'Bugün (gün kapanınca mühürlenir)',
    ];
}
