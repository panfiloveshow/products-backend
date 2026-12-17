<?php

namespace App\Listeners;

use App\Events\ShipmentStatusChanged;
use App\Models\Shipment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Слушатель для отправки уведомлений о смене статуса поставки.
 *
 * Отправляет уведомления через:
 * - Логирование (всегда)
 * - CRM-уведомления (для критических и финальных статусов при наличии service token)
 * - Подписанный HTTPS Webhook (опционально)
 */
class SendShipmentStatusNotification implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'notifications';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $timeout = 30;

    public function handle(ShipmentStatusChanged $event): void
    {
        $shipment = $event->shipment;

        // Всегда логируем изменение статуса
        Log::info('Shipment status changed', [
            'shipment_id' => $shipment->id,
            'shipment_name' => $shipment->name,
            'marketplace' => $shipment->marketplace,
            'old_status' => $event->oldStatus,
            'new_status' => $event->newStatus,
            'description' => $event->getDescription(),
        ]);

        // Критические уведомления для отклонённых поставок
        if ($event->isCritical()) {
            $this->sendCriticalNotification($event);
        }

        // Уведомление о завершении поставки
        if ($event->isCompleted()) {
            $this->sendCompletionNotification($event);
        }

        // Webhook уведомления (если настроены)
        $this->sendWebhookNotification($event);
    }

    public function failed(ShipmentStatusChanged $event, \Throwable $exception): void
    {
        Log::error('SendShipmentStatusNotification failed after retries', [
            'shipment_id' => $event->shipment->id,
            'old_status' => $event->oldStatus,
            'new_status' => $event->newStatus,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * Отправка критического уведомления
     */
    private function sendCriticalNotification(ShipmentStatusChanged $event): void
    {
        $shipment = $event->shipment;

        Log::warning('CRITICAL: Shipment rejected', [
            'shipment_id' => $shipment->id,
            'shipment_name' => $shipment->name,
            'marketplace' => $shipment->marketplace,
            'rejection_reason' => $shipment->logistics_approval['comment'] ?? 'Не указана',
        ]);

        $this->forwardToCrmNotifications($event);
    }

    /**
     * Отправка уведомления о завершении
     */
    private function sendCompletionNotification(ShipmentStatusChanged $event): void
    {
        $shipment = $event->shipment;

        Log::info('Shipment delivered successfully', [
            'shipment_id' => $shipment->id,
            'shipment_name' => $shipment->name,
            'marketplace' => $shipment->marketplace,
            'delivered_at' => $shipment->delivered_at?->toIso8601String(),
            'total_items' => $shipment->total_items,
            'total_quantity' => $shipment->total_quantity,
        ]);

        $this->forwardToCrmNotifications($event);
    }

    /**
     * Пересылка критических/финальных статусов поставки в CRM-уведомления (05 API).
     */
    private function forwardToCrmNotifications(ShipmentStatusChanged $event): void
    {
        $shipment = $event->shipment;
        $workspaceId = (int) ($shipment->workspace_id ?? 0);
        $serviceToken = trim((string) (config('services.crm.service_token') ?? ''));

        if ($workspaceId <= 0 || $serviceToken === '') {
            return;
        }

        $recipientIds = $this->resolveCrmRecipientIds($shipment);
        if ($recipientIds === []) {
            Log::debug('Skipping CRM shipment notification: no numeric recipient user IDs available', [
                'shipment_id' => $shipment->id,
                'workspace_id' => $workspaceId,
            ]);

            return;
        }

        $baseUrl = rtrim((string) (config('services.sellico.base_url') ?: 'https://sellico.ru/api'), '/');
        $isCritical = $event->isCritical();

        $title = $isCritical
            ? "Поставка отклонена: {$shipment->name}"
            : "Поставка доставлена: {$shipment->name}";

        $message = $isCritical
            ? "Поставка «{$shipment->name}» ({$shipment->marketplace}) отклонена. Причина: ".($shipment->logistics_approval['comment'] ?? 'Не указана')
            : "Поставка «{$shipment->name}» ({$shipment->marketplace}) успешно доставлена. Позиций: {$shipment->total_items}, единиц: {$shipment->total_quantity}.";

        $payload = [
            'user_ids' => $recipientIds,
            'type' => $isCritical ? 'shipment_rejected' : 'shipment_delivered',
            'title' => mb_substr($title, 0, 255),
            'message' => $message,
            'entity_type' => 'shipment',
            'data' => [
                'shipment_id' => $shipment->id,
                'shipment_name' => $shipment->name,
                'marketplace' => $shipment->marketplace,
                'old_status' => $event->oldStatus,
                'new_status' => $event->newStatus,
                'external_supply_id' => $shipment->external_supply_id,
            ],
        ];

        try {
            $response = Http::timeout(10)
                ->withToken($serviceToken)
                ->acceptJson()
                ->post("{$baseUrl}/workspaces/{$workspaceId}/notifications", $payload);

            if (! $response->successful()) {
                Log::error('Failed to forward shipment notification to CRM', [
                    'shipment_id' => $shipment->id,
                    'workspace_id' => $workspaceId,
                    'status' => $response->status(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Exception while forwarding shipment notification to CRM', [
                'shipment_id' => $shipment->id,
                'workspace_id' => $workspaceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function resolveCrmRecipientIds(Shipment $shipment): array
    {
        $candidates = [
            $shipment->created_by,
            is_array($shipment->logistics_approval) ? ($shipment->logistics_approval['user_id'] ?? null) : null,
            is_array($shipment->logistics_approval) ? ($shipment->logistics_approval['approved_by'] ?? null) : null,
        ];

        $ids = [];
        foreach ($candidates as $candidate) {
            if (is_int($candidate) && $candidate > 0) {
                $ids[] = $candidate;
            } elseif (is_string($candidate) && ctype_digit($candidate) && (int) $candidate > 0) {
                $ids[] = (int) $candidate;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Отправка webhook уведомления
     */
    private function sendWebhookNotification(ShipmentStatusChanged $event): void
    {
        $webhookUrl = trim((string) (config('services.shipments.webhook_url') ?? ''));

        if ($webhookUrl === '') {
            return;
        }

        $shipment = $event->shipment;

        if (! $this->isAllowedWebhookUrl($webhookUrl)) {
            Log::warning('Refused shipment webhook notification to disallowed URL', [
                'shipment_id' => $shipment->id,
                'scheme' => parse_url($webhookUrl, PHP_URL_SCHEME),
                'host' => parse_url($webhookUrl, PHP_URL_HOST),
            ]);

            return;
        }

        $payload = [
            'event' => 'shipment.status_changed',
            'timestamp' => now()->toIso8601String(),
            'data' => [
                'shipment_id' => $shipment->id,
                'shipment_name' => $shipment->name,
                'marketplace' => $shipment->marketplace,
                'old_status' => $event->oldStatus,
                'new_status' => $event->newStatus,
                'external_supply_id' => $shipment->external_supply_id,
            ],
        ];

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $request = Http::timeout(10)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders(['Content-Type' => 'application/json']);

        $webhookSecret = (string) (config('services.shipments.webhook_secret') ?? '');
        if ($webhookSecret !== '') {
            $request = $request->withHeaders([
                'X-Webhook-Signature' => 'sha256='.hash_hmac('sha256', $jsonBody, $webhookSecret),
            ]);
        }

        try {
            $response = $request
                ->withBody($jsonBody, 'application/json')
                ->post($webhookUrl);
        } catch (ConnectionException $e) {
            Log::error('Connection error sending shipment webhook notification', [
                'shipment_id' => $shipment->id,
                'webhook_host' => parse_url($webhookUrl, PHP_URL_HOST),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if (! $response->successful()) {
            $status = $response->status();
            Log::error('Shipment webhook notification failed', [
                'shipment_id' => $shipment->id,
                'webhook_host' => parse_url($webhookUrl, PHP_URL_HOST),
                'status' => $status,
            ]);

            if ($status >= 500) {
                throw new \RuntimeException("Shipment webhook returned HTTP {$status}");
            }
        }
    }

    private function isAllowedWebhookUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        return true;
    }
}
