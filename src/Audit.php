<?php
declare(strict_types=1);

namespace Damga;

/** Yalnızca eklenebilir denetim izi. UPDATE/DELETE tetikleyicilerle engelli. */
final class Audit
{
    public static function log(string $action, string $entity, ?string $entityId = null, array|string|null $detail = null): void
    {
        if (is_array($detail)) {
            $detail = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        // entity_id VARCHAR(32): dışarıdan gelen uzun değerler (ör. dizin kullanıcı adı) kaydı düşürmesin.
        if ($entityId !== null && mb_strlen($entityId) > 32) {
            $detail = trim("[$entityId] " . (string) $detail);
            $entityId = mb_substr($entityId, 0, 31) . '…';
        }
        Db::exec(
            'INSERT INTO audit_log (user_id, action, entity, entity_id, detail, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [Auth::id(), $action, $entity, $entityId, $detail, client_ip()]
        );
    }
}
