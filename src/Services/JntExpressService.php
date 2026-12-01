<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Jnt\Builders\OrderBuilder;
use AIArmada\Jnt\Contracts\CarrierTransport;
use AIArmada\Jnt\Contracts\CarrierTransportFactory;
use AIArmada\Jnt\Data\AddressData;
use AIArmada\Jnt\Data\ItemData;
use AIArmada\Jnt\Data\OrderData;
use AIArmada\Jnt\Data\PackageInfoData;
use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Enums\CancellationReason;
use AIArmada\Jnt\Exceptions\JntApiException;
use AIArmada\Jnt\Exceptions\JntConfigurationException;
use AIArmada\Jnt\Exceptions\JntValidationException;
use AIArmada\Jnt\Features\Tracking\Api\TrackingPollCache;
use AIArmada\Jnt\Support\FieldNameConverter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class JntExpressService
{
    protected ?CarrierTransport $client = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected readonly CarrierTransportFactory $transportFactory,
        protected readonly ?string $customerCode,
        protected readonly ?string $password,
        protected readonly array $config = [],
        protected ?TrackingPollCache $pollCache = null,
    ) {
        // Client is now lazy-loaded on first use
    }

    /**
     * Option 1: Builder Pattern (for complex orders)
     */
    public function createOrderBuilder(): OrderBuilder
    {
        return new OrderBuilder($this->getCustomerCode(), $this->getPassword());
    }

    /**
     * Option 2: Direct method with data objects (type-safe)
     *
     * @param  array<ItemData>  $items
     * @param  array<string, mixed>  $additionalData
     */
    public function createOrder(
        AddressData $sender,
        AddressData $receiver,
        array $items,
        PackageInfoData $packageInfo,
        ?string $orderId = null,
        array $additionalData = [],
    ): OrderData {
        $customerCode = $this->getCustomerCode();
        $password = $this->getPassword();

        $orderData = [
            'txlogisticId' => $orderId ?? 'TXN-' . (string) Str::ulid(),
            'actionType' => 'add',
            'serviceType' => '1',
            'payType' => 'PP_PM',
            'expressType' => 'EZ',
            'customerCode' => $customerCode,
            'password' => $password,
            'sender' => $sender->toApiArray(),
            'receiver' => $receiver->toApiArray(),
            'items' => array_map(fn (ItemData $item): array => $item->toApiArray(), $items),
            'packageInfo' => $packageInfo->toApiArray(),
            ...$additionalData,
        ];

        return $this->createOrderFromArray($orderData);
    }

    /**
     * Option 3: Array passthrough (unsafe-advanced, intentionally unvalidated).
     *
     * The payload is posted to the carrier verbatim with no local validation;
     * malformed input fails at the carrier with a JntApiException instead of a
     * local JntValidationException. Prefer createOrder() or createOrderBuilder()
     * for validated input. Callers passing user-supplied arrays must validate
     * them first.
     *
     * @param  array<string, mixed>  $orderData
     */
    public function createOrderFromArray(array $orderData): OrderData
    {
        $response = $this->getClient()->post('/api/order/addOrder', $orderData);

        try {
            return OrderData::fromApiArray($this->responseData($response, '/api/order/addOrder'));
        } catch (InvalidArgumentException $e) {
            throw JntApiException::invalidApiResponse('/api/order/addOrder', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function queryOrder(string $orderId): array
    {
        $response = $this->getClient()->post('/api/order/getOrders', [
            'customerCode' => $this->getCustomerCode(),
            'password' => $this->getPassword(),
            'txlogisticId' => $orderId,
        ]);

        return $this->responseData($response, '/api/order/getOrders');
    }

    /**
     * Cancel an order.
     *
     * Cancels an existing order. Accepts either a predefined CancellationReason enum
     * or a custom string reason. Using the enum provides better type safety and
     * business logic helpers (requiresCustomerContact, isMerchantResponsibility, etc.).
     *
     * @param  string  $orderId  The merchant's order ID (txlogisticId)
     * @param  CancellationReason|string  $reason  Cancellation reason (enum recommended)
     * @param  string|null  $trackingNumber  Optional J&T tracking number (billCode)
     * @return array<string, mixed> Response data from API
     *
     * @throws JntApiException If API returns error
     *
     * @example
     * ```php
     * // Using predefined enum (recommended)
     * $result = $service->cancelOrder('ORDER123', CancellationReason::OUT_OF_STOCK);
     *
     * // Check if customer contact required
     * if (CancellationReason::OUT_OF_STOCK->requiresCustomerContact()) {
     *     // Notify customer about cancellation
     * }
     *
     * // Using custom string (for flexibility)
     * $result = $service->cancelOrder('ORDER123', 'Custom cancellation reason');
     * ```
     */
    /**
     * @return array<string, mixed>
     */
    public function cancelOrder(string $orderId, CancellationReason | string $reason, ?string $trackingNumber = null): array
    {
        $payload = [
            'customerCode' => $this->getCustomerCode(),
            'password' => $this->getPassword(),
            'txlogisticId' => $orderId,
            'reason' => $reason instanceof CancellationReason ? $reason->value : $reason,
        ];

        if ($trackingNumber !== null) {
            $payload['billCode'] = $trackingNumber;
        }

        $response = $this->getClient()->post('/api/order/cancelOrder', $payload);

        return $this->responseData($response, '/api/order/cancelOrder');
    }

    /**
     * @return array<string, mixed>
     */
    public function printOrder(string $orderId, ?string $trackingNumber = null, ?string $templateName = null): array
    {
        $payload = [
            'customerCode' => $this->getCustomerCode(),
            'password' => $this->getPassword(),
            'txlogisticId' => $orderId,
        ];

        if ($trackingNumber !== null) {
            $payload['billCode'] = $trackingNumber;
        }

        if ($templateName !== null) {
            $payload['templateName'] = $templateName;
        }

        $response = $this->getClient()->post('/api/order/printOrder', $payload);

        return $this->responseData($response, '/api/order/printOrder');
    }

    public function trackParcel(?string $orderId = null, ?string $trackingNumber = null): TrackingData
    {
        if ($orderId === null && $trackingNumber === null) {
            throw JntValidationException::requiredFieldMissing('orderId or trackingNumber');
        }

        $cachedTrackingData = $this->cachedTrackingData($orderId, $trackingNumber);

        if ($cachedTrackingData instanceof TrackingData) {
            return $cachedTrackingData;
        }

        $payload = [
            'customerCode' => $this->getCustomerCode(),
            'password' => $this->getPassword(),
        ];

        if ($orderId !== null) {
            $payload['txlogisticId'] = $orderId;
        }

        if ($trackingNumber !== null) {
            $payload['billCode'] = $trackingNumber;
        }

        $response = $this->getClient()->post('/api/logistics/trace', $payload);

        try {
            $trackingData = TrackingData::fromApiArray($this->responseData($response, '/api/logistics/trace'));

            if (! $this->matchesTrackingRequest($trackingData, $orderId, $trackingNumber)) {
                throw new InvalidArgumentException('Tracking response does not match the requested identifiers.');
            }
        } catch (InvalidArgumentException $e) {
            throw JntApiException::invalidApiResponse('/api/logistics/trace', $e->getMessage());
        }

        $this->cacheTrackingData($trackingData, $orderId, $trackingNumber);

        return $trackingData;
    }

    private function cachedTrackingData(?string $orderId, ?string $trackingNumber): ?TrackingData
    {
        $debounceMinutes = $this->trackingPollingDebounceMinutes();

        if ($debounceMinutes === 0) {
            return null;
        }

        foreach ($this->trackingCacheIdentifiers($orderId, $trackingNumber) as $identifier) {
            $cached = $this->pollCache()->get($this->trackingCacheKey($identifier));

            if (! is_array($cached) || ! is_string($cached['last_polled_at'] ?? null) || ! is_array($cached['tracking_data'] ?? null)) {
                continue;
            }

            try {
                $lastPolledAt = CarbonImmutable::parse($cached['last_polled_at']);

                if (! $lastPolledAt->greaterThan(CarbonImmutable::now()->subMinutes($debounceMinutes))) {
                    continue;
                }

                $trackingData = TrackingData::fromApiArray($cached['tracking_data']);

                if ($this->matchesTrackingRequest($trackingData, $orderId, $trackingNumber)) {
                    return $trackingData;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    private function cacheTrackingData(TrackingData $trackingData, ?string $orderId, ?string $trackingNumber): void
    {
        $debounceMinutes = $this->trackingPollingDebounceMinutes();

        if ($debounceMinutes === 0) {
            return;
        }

        $cached = [
            'last_polled_at' => CarbonImmutable::now()->toIso8601String(),
            'tracking_data' => $trackingData->toApiArray(),
        ];
        foreach ($this->trackingCacheIdentifiers($orderId, $trackingNumber, $trackingData) as $identifier) {
            $this->pollCache()->put(
                $this->trackingCacheKey($identifier),
                $cached,
                $debounceMinutes * 60 + random_int(0, 60),
            );
        }
    }

    private function pollCache(): TrackingPollCache
    {
        return $this->pollCache ??= app(TrackingPollCache::class);
    }

    /**
     * @return list<string>
     */
    private function trackingCacheIdentifiers(?string $orderId, ?string $trackingNumber, ?TrackingData $trackingData = null): array
    {
        $identifiers = [];

        foreach ([$orderId, $trackingData?->orderId] as $id) {
            if ($id !== null && $id !== '') {
                $identifiers[] = 'order:' . $id;
            }
        }

        foreach ([$trackingNumber, $trackingData?->trackingNumber] as $number) {
            if ($number !== null && $number !== '') {
                $identifiers[] = 'tracking:' . $number;
            }
        }

        return array_values(array_unique($identifiers));
    }

    private function matchesTrackingRequest(TrackingData $data, ?string $orderId, ?string $trackingNumber): bool
    {
        return ($trackingNumber === null || $data->trackingNumber === $trackingNumber)
            && ($orderId === null || $data->orderId === null || $data->orderId === $orderId);
    }

    private function trackingCacheKey(string $identifier): string
    {
        return 'jnt.tracking.poll.' . hash('sha256', serialize([
            $this->config['environment'] ?? null,
            $this->config['api_account'] ?? null,
            $this->customerCode,
            $identifier,
        ]));
    }

    private function trackingPollingDebounceMinutes(): int
    {
        return max(0, (int) ($this->config['tracking']['polling_debounce_minutes'] ?? 15));
    }

    /**
     * Batch create multiple orders.
     *
     * Creates multiple orders in a single operation with intelligent error handling.
     * Returns both successful orders and failed attempts for processing.
     *
     * Accepts clean field names (orderId, trackingNumber) which are automatically
     * converted to J&T API format internally for consistency with the rest of the package.
     *
     * @param  array<array<string, mixed>>  $ordersData  Array of order data arrays with clean field names
     * @return array{successful: array<OrderData>, failed: array<array{orderId: string, error: string, exception: Throwable}>}
     *
     * @example
     * ```php
     * $orders = [
     *     ['orderId' => 'ORDER1', 'sender' => [...], ...],
     *     ['orderId' => 'ORDER2', 'sender' => [...], ...],
     * ];
     *
     * $result = $service->batchCreateOrders($orders);
     *
     * foreach ($result['successful'] as $order) {
     *     echo "Created: {$order->orderId}\n";
     * }
     *
     * foreach ($result['failed'] as $failure) {
     *     echo "Failed {$failure['orderId']}: {$failure['error']}\n";
     * }
     * ```
     */
    public function batchCreateOrders(array $ordersData): array
    {
        $successful = [];
        $failed = [];

        foreach ($ordersData as $orderData) {
            try {
                // Convert clean field names to J&T API format
                $apiOrderData = FieldNameConverter::convert($orderData);

                $order = $this->createOrderFromArray($apiOrderData);
                $successful[] = $order;
            } catch (Throwable $e) {
                // Support both clean (orderId) and API (txlogisticId) field names for error reporting
                $orderId = $orderData['orderId'] ?? $orderData['txlogisticId'] ?? 'unknown';
                $failed[] = [
                    'orderId' => $orderId,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ];
            }
        }

        return [
            'successful' => $successful,
            'failed' => $failed,
        ];
    }

    /**
     * Batch track multiple parcels using parallel execution.
     *
     * Retrieves tracking information for multiple orders/parcels concurrently.
     * Uses Laravel's Concurrency facade to run API calls in parallel, significantly
     * improving performance when tracking many parcels.
     *
     * Performance: 10 parcels × 300ms = 3s sequential → ~300ms concurrent
     *
     * @param  array<string>  $orderIds  Array of order IDs to track
     * @param  array<string>  $trackingNumbers  Array of tracking numbers to track
     * @return array{successful: array<TrackingData>, failed: array<array{identifier: string, type: string, error: string}>}
     *
     * @example
     * ```php
     * // Track by order IDs (runs in parallel)
     * $result = $service->batchTrackParcels(orderIds: ['ORDER1', 'ORDER2', 'ORDER3']);
     *
     * // Track by tracking numbers (runs in parallel)
     * $result = $service->batchTrackParcels(trackingNumbers: ['TN001', 'TN002']);
     *
     * // Mixed (all run in parallel)
     * $result = $service->batchTrackParcels(
     *     orderIds: ['ORDER1'],
     *     trackingNumbers: ['TN002']
     * );
     * ```
     */
    public function batchTrackParcels(array $orderIds = [], array $trackingNumbers = []): array
    {
        $successful = [];
        $failed = [];

        // Build concurrent tasks - pass primitives only to avoid serialization issues
        // Each closure will resolve a fresh service instance in its child process.
        // Tasks use list keys so duplicate identifiers are preserved, not collapsed.
        $tasks = [];
        $inOwnerContext = $this->requiresLocalBatchExecution();

        // Tasks for order IDs
        foreach (array_values($orderIds) as $index => $orderId) {
            $tasks["order:{$index}:{$orderId}"] = $inOwnerContext
                ? fn (): array => self::executeTrackingTask($orderId, null, $this)
                : static fn (): array => self::executeTrackingTask(
                    orderId: $orderId,
                    trackingNumber: null,
                );
        }

        // Tasks for tracking numbers
        foreach (array_values($trackingNumbers) as $index => $trackingNumber) {
            $tasks["tracking:{$index}:{$trackingNumber}"] = $inOwnerContext
                ? fn (): array => self::executeTrackingTask(null, $trackingNumber, $this)
                : static fn (): array => self::executeTrackingTask(
                    orderId: null,
                    trackingNumber: $trackingNumber,
                );
        }

        // If no tasks, return early
        if ($tasks === []) {
            return ['successful' => [], 'failed' => []];
        }

        // Execute tracking requests in bounded parallel chunks
        /** @var list<(array{success: true, data: TrackingData, identifier: string, type: string}|array{success: false, error: string, identifier: string, type: string})> $results */
        $results = $this->runTasksInChunks($tasks, $inOwnerContext);

        // Process results
        foreach ($results as $result) {
            if ($result['success']) {
                $successful[] = $result['data'];
            } else {
                $failed[] = [
                    'identifier' => $result['identifier'],
                    'type' => $result['type'],
                    'error' => $result['error'],
                ];
            }
        }

        return [
            'successful' => $successful,
            'failed' => $failed,
        ];
    }

    /**
     * Batch cancel multiple orders.
     *
     * Cancels multiple orders in a single operation. All orders will use the same
     * cancellation reason. For different reasons per order, call cancelOrder individually.
     *
     * @param  array<string>  $orderIds  Array of order IDs to cancel
     * @param  CancellationReason|string  $reason  Cancellation reason
     * @return array{successful: array<array{orderId: string, data: array<string, mixed>}>, failed: array<array{orderId: string, error: string, exception: Throwable}>}
     *
     * @example
     * ```php
     * use AIArmada\Jnt\Enums\CancellationReason;
     *
     * $result = $service->batchCancelOrders(
     *     orderIds: ['ORDER1', 'ORDER2', 'ORDER3'],
     *     reason: CancellationReason::OUT_OF_STOCK
     * );
     *
     * echo "Cancelled: " . count($result['successful']) . "\n";
     * echo "Failed: " . count($result['failed']) . "\n";
     * ```
     */
    public function batchCancelOrders(array $orderIds, CancellationReason | string $reason): array
    {
        $successful = [];
        $failed = [];

        foreach ($orderIds as $orderId) {
            try {
                $data = $this->cancelOrder($orderId, $reason);
                $successful[] = [
                    'orderId' => $orderId,
                    'data' => $data,
                ];
            } catch (Throwable $e) {
                $failed[] = [
                    'orderId' => $orderId,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ];
            }
        }

        return [
            'successful' => $successful,
            'failed' => $failed,
        ];
    }

    /**
     * Batch print waybills for multiple orders using parallel execution.
     *
     * Prints waybills for multiple orders concurrently. All waybills will use
     * the same template if specified.
     *
     * Performance: 10 waybills × 500ms = 5s sequential → ~500ms concurrent
     *
     * @param  array<string>  $orderIds  Array of order IDs to print
     * @param  string|null  $templateName  Optional template name for all waybills
     * @return array{successful: array<array{orderId: string, data: array<string, mixed>}>, failed: array<array{orderId: string, error: string}>}
     *
     * @example
     * ```php
     * $result = $service->batchPrintWaybills(
     *     orderIds: ['ORDER1', 'ORDER2', 'ORDER3'],
     *     templateName: 'CUSTOM_TEMPLATE'
     * );
     *
     * foreach ($result['successful'] as $waybill) {
     *     // Save or process waybill data
     *     file_put_contents(
     *         "waybill_{$waybill['orderId']}.pdf",
     *         base64_decode($waybill['data']['content'])
     *     );
     * }
     * ```
     */
    public function batchPrintWaybills(array $orderIds, ?string $templateName = null): array
    {
        if (empty($orderIds)) {
            return ['successful' => [], 'failed' => []];
        }

        // Build concurrent tasks - pass primitives only. Tasks use list keys
        // so duplicate order IDs are preserved, not collapsed.
        $tasks = [];
        $inOwnerContext = $this->requiresLocalBatchExecution();
        foreach (array_values($orderIds) as $index => $orderId) {
            $tasks["print:{$index}:{$orderId}"] = $inOwnerContext
                ? fn (): array => self::executePrintTask($orderId, $templateName, $this)
                : static fn (): array => self::executePrintTask($orderId, $templateName);
        }

        // Execute print requests in bounded parallel chunks
        /** @var list<(array{success: true, orderId: string, data: array<string, mixed>}|array{success: false, orderId: string, error: string})> $results */
        $results = $this->runTasksInChunks($tasks, $inOwnerContext);

        $successful = [];
        $failed = [];

        foreach ($results as $result) {
            if ($result['success']) {
                $successful[] = [
                    'orderId' => $result['orderId'],
                    'data' => $result['data'],
                ];
            } else {
                $failed[] = [
                    'orderId' => $result['orderId'],
                    'error' => $result['error'],
                ];
            }
        }

        return [
            'successful' => $successful,
            'failed' => $failed,
        ];
    }

    /**
     * Lazy load the HTTP client only when needed
     */
    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function responseData(array $response, string $endpoint): array
    {
        $data = $response['data'] ?? null;

        if (! is_array($data)) {
            throw JntApiException::invalidApiResponse($endpoint, 'Missing or invalid response data.');
        }

        return $data;
    }

    protected function getClient(): CarrierTransport
    {
        return $this->client ??= $this->transportFactory->create($this->config);
    }

    protected function getCustomerCode(): string
    {
        if ($this->customerCode === null || $this->customerCode === '') {
            throw JntConfigurationException::missingCustomerCode();
        }

        return $this->customerCode;
    }

    protected function getPassword(): string
    {
        if ($this->password === null || $this->password === '') {
            throw JntConfigurationException::missingPassword();
        }

        return $this->password;
    }

    private function requiresLocalBatchExecution(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('jnt.owner')->enabled || OwnerContext::resolve() !== null;
    }

    /**
     * Run concurrency tasks in bounded chunks so huge batches cannot exhaust
     * processes or connections.
     *
     * @param  array<string, callable>  $tasks
     * @return list<mixed>
     */
    private function runTasksInChunks(array $tasks, bool $local): array
    {
        $chunkSize = max(1, (int) config('jnt.batch.concurrency_chunk_size', 25));
        $results = [];

        foreach (array_chunk($tasks, $chunkSize, true) as $chunk) {
            /** @var array<string, mixed> $chunkResults */
            $chunkResults = $local
                ? array_map(static fn (callable $task): mixed => $task(), $chunk)
                : Concurrency::run($chunk);

            foreach ($chunkResults as $result) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * Execute a single tracking task in a child process.
     *
     * This static method is called in child processes during concurrent execution.
     * It resolves a fresh JntExpressService instance to ensure proper initialization.
     *
     * @return (array{success: true, data: TrackingData, identifier: string, type: string}|array{success: false, error: string, identifier: string, type: string})
     */
    private static function executeTrackingTask(?string $orderId, ?string $trackingNumber, ?self $service = null): array
    {
        $identifier = $orderId ?? $trackingNumber ?? '';
        $type = $orderId !== null ? 'orderId' : 'trackingNumber';

        try {
            // Resolve a fresh service instance in the child process
            /** @var JntExpressService $service */
            $service ??= app(self::class);
            $tracking = $service->trackParcel(orderId: $orderId, trackingNumber: $trackingNumber);

            return [
                'success' => true,
                'data' => $tracking,
                'identifier' => $identifier,
                'type' => $type,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'identifier' => $identifier,
                'type' => $type,
            ];
        }
    }

    /**
     * Execute a single print task in a child process.
     *
     * @return (array{success: true, orderId: string, data: array<string, mixed>}|array{success: false, orderId: string, error: string})
     */
    private static function executePrintTask(string $orderId, ?string $templateName, ?self $service = null): array
    {
        try {
            /** @var JntExpressService $service */
            $service ??= app(self::class);
            $data = $service->printOrder($orderId, null, $templateName);

            return [
                'success' => true,
                'orderId' => $orderId,
                'data' => $data,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'orderId' => $orderId,
                'error' => $e->getMessage(),
            ];
        }
    }
}
