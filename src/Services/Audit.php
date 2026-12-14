<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Http;

final class Audit
{
    public static function event(string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null): void
    {
        Db::insert('audit_events', [
            'user_id'    => Auth::id() ?: null,
            'action'     => $action,
            'entity'     => $entity,
            'entity_id'  => $entityId,
            'details'    => $details,
            'ip_address' => Http::ip(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
