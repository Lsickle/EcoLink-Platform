<?php

namespace App\Services\MailHistory;

use App\Models\MailNotification;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Spec 024 (contracts §1 y §5; FR-007, FR-012, RN-NOT-131): filtros del
 * historial de correos, compartidos por la lista y la exportación (el CSV trae
 * exactamente las filas de la lista). Las fechas son días en hora de Bogotá.
 */
final class MailHistoryQuery
{
    /** @var list<string> */
    public const FILTERS = ['status', 'category', 'mail_type', 'organization_id', 'recipient', 'from', 'to', 'q'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'string', Rule::in(MailNotification::STATUSES)],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(MailNotification::CATEGORIES)],
            'mail_type' => ['sometimes', 'nullable', 'string', 'max:80'],
            'organization_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'recipient' => ['sometimes', 'nullable', 'string', 'max:255'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * Solo los filtros con valor, en el orden de `FILTERS` (para la auditoría).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function filters(array $validated): array
    {
        return collect(self::FILTERS)
            ->filter(fn (string $key) => filled($validated[$key] ?? null))
            ->mapWithKeys(fn (string $key) => [$key => $validated[$key]])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<MailNotification>
     */
    public static function build(array $filters): Builder
    {
        $timezone = Organization::DEFAULT_TIMEZONE;

        return MailNotification::query()
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query->where('category', $category))
            ->when($filters['mail_type'] ?? null, fn (Builder $query, string $type) => $query->where('mail_type', $type))
            ->when($filters['organization_id'] ?? null, fn (Builder $query, $organizationId) => $query->where('organization_id', (int) $organizationId))
            ->when($filters['recipient'] ?? null, function (Builder $query, string $recipient) {
                $like = '%'.addcslashes($recipient, '%_\\').'%';

                $query->where(fn (Builder $match) => $match
                    ->where('recipient_email', 'ILIKE', $like)
                    ->orWhereHas('recipientUser', fn (Builder $user) => $user
                        ->where('username', 'ILIKE', $like)
                        ->orWhereHas('person', fn (Builder $person) => $person->where('full_name', 'ILIKE', $like))));
            })
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from, $timezone)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to, $timezone)->endOfDay()))
            ->when($filters['q'] ?? null, fn (Builder $query, string $q) => $query->where('subject', 'ILIKE', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
