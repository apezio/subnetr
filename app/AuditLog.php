<?php
declare(strict_types=1);

namespace App;

final class AuditLog
{
    /**
     * Append a single audit log row. Never updates existing rows.
     *
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     */
    public static function record(
        string $action,
        string $entityType,
        string $entityRef,
        string $summary,
        ?int $adminId = null,
        ?array $before = null,
        ?array $after = null
    ): void {
        $sql = 'INSERT INTO audit_log
                (ts, admin_id, action, entity_type, entity_ref, summary, before_json, after_json)
                VALUES (:ts, :admin_id, :action, :entity_type, :entity_ref, :summary, :before_json, :after_json)';
        Db::exec($sql, [
            'ts'          => Db::now(),
            'admin_id'    => $adminId,
            'action'      => $action,
            'entity_type' => $entityType,
            'entity_ref'  => $entityRef,
            'summary'     => $summary,
            'before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'after_json'  => $after  === null ? null : json_encode($after,  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
