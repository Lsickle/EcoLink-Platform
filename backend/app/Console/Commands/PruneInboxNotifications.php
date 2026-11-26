<?php

namespace App\Console\Commands;

use App\Models\InboxNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 022 (FR-015, research R7; T022 H4, Clarification 20): borra por lotes
 * las notificaciones de la bandeja
 *   - leídas o archivadas hace más de 30 días
 *     (`GREATEST(read_at, archived_at) < now() - 30 días`);
 *   - no leídas creadas hace más de 180 días;
 *   - todas las de usuarios desactivados o borrados (soft delete).
 * Programado diario en `routes/console.php`; requiere el scheduler en
 * producción.
 */
class PruneInboxNotifications extends Command
{
    public const RETENTION_DAYS = 30;

    public const UNREAD_RETENTION_DAYS = 180;

    protected $signature = 'notifications:prune-inbox {--chunk=1000 : Filas por lote}';

    protected $description = 'Borra las notificaciones de la bandeja leídas o archivadas hace más de 30 días, las no leídas de más de 180 y las de usuarios desactivados o borrados.';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $unreadCutoff = now()->subDays(self::UNREAD_RETENTION_DAYS);
        $deleted = 0;

        do {
            $ids = InboxNotification::query()
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $read) => $read->whereNotNull('read_at')->whereRaw('GREATEST(read_at, archived_at) < ?', [$cutoff]))
                    ->orWhere(fn (Builder $unread) => $unread->whereNull('read_at')->where('created_at', '<', $unreadCutoff))
                    ->orWhereExists(fn ($users) => $users->selectRaw('1')->from('users')
                        ->whereColumn('users.id', 'inbox_notifications.user_id')
                        ->where(fn ($inactive) => $inactive->where('users.is_active', false)->orWhereNotNull('users.deleted_at'))))
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            $deleted += $ids->isEmpty() ? 0 : InboxNotification::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === $chunk);

        $this->info("Notificaciones depuradas: {$deleted}.");

        return self::SUCCESS;
    }
}
