<?php

declare(strict_types=1);

namespace Montelibero\BSN\TFM;

use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use Montelibero\BSN\BSN;
use Montelibero\BSN\CouncilSnapshot;
use Montelibero\BSN\EurmtlReport2Config as Eurmtl;
use Montelibero\BSN\PaymentTransactionBuilder;
use RuntimeException;
use Soneso\StellarSDK\AssetTypeCreditAlphanum;
use Soneso\StellarSDK\Responses\Operations\OperationResponse;
use Soneso\StellarSDK\Responses\Operations\OperationType;
use Soneso\StellarSDK\Responses\Operations\PaymentOperationResponse;
use Soneso\StellarSDK\StellarSDK;
use Throwable;

final class TfmDonations
{
    public const MAIN = 'GDOJK7UAUMQX5IZERYPNBPQYQ3SHPKGLF5MBUKWLDL2UV2AY6BIS3TFM';
    public const IN = 'GCSAXEHZBQY65URLO6YYDOCTRLIGTNMGCQHVW2RZPFNPTEJN6VN7TFIN';

    // Public StellarExpert history, reconciled with Horizon through the last payment in donations.csv.
    private const ARCHIVE_AT = '2026-12-26T15:04:10Z';
    private const ARCHIVE_CURSOR = 283508347372609537;
    private const ARCHIVE_COUNT = 269;
    private readonly string $collection;

    public function __construct(
        private readonly StellarSDK $Stellar,
        private readonly Manager $Mongo,
        string $database,
    ) {
        $this->collection = $database . '.tfm_donations';
    }

    public function load(int $now, bool $refresh): array
    {
        $stale = false;
        try {
            $state = current($this->Mongo->executeQuery($this->collection, new Query(['_id' => 'sync']))->toArray());
            $checked = $state->checked ?? 0;
            $cursor = $state->cursor ?? self::ARCHIVE_CURSOR;
            if (!$state) {
                $payments = array_reverse(self::archive());
                $this->store($payments, $cursor, 0, count($payments));
            } else {
                // Ignore any records written by an unfinished batch ahead of this checkpoint.
                $query = new Query(['position' => ['$lte' => $cursor]], ['sort' => ['at' => -1, 'position' => -1]]);
                $records = $this->Mongo->executeQuery($this->collection, $query);
                $records->setTypeMap(['root' => 'array']);
                $payments = $records->toArray();
                if (count($payments) < self::ARCHIVE_COUNT || (isset($state->size) && $state->size !== count($payments))) {
                    throw new RuntimeException('Incomplete TFM archive');
                }
            }
            if ($refresh || $checked <= $now - CouncilSnapshot::TTL) {
                try {
                    [$new, $cursor] = $this->since($cursor);
                    $this->store($new, $cursor, $now, count($payments) + count($new));
                    $payments = array_merge($new, $payments);
                    $checked = $now;
                } catch (Throwable $Error) {
                    error_log('TFM history sync failed: ' . $Error::class);
                    $stale = true;
                }
            }
        } catch (Throwable $Error) {
            error_log('TFM history unavailable: ' . $Error::class);
            $payments = array_reverse(self::archive());
            $checked = 0;
            $stale = true;
        }

        return [
            'checked' => $checked ?: strtotime(self::ARCHIVE_AT),
            'stale' => $stale,
            'latest' => array_slice($payments, 0, 15),
            'all' => self::totals($payments),
            'year' => self::totals($payments, $now - 365 * 86400),
        ];
    }

    private function store(array $payments, int $cursor, int $checked, int $size): void
    {
        // Ordered, idempotent writes. A failed batch can be replayed, a slower reader cannot rewind the cursor.
        $Bulk = new BulkWrite(['ordered' => true]);
        foreach ($payments as $payment) {
            $id = $payment['hash'] . ':' . $payment['operation'];
            $Bulk->update(['_id' => $id], ['$setOnInsert' => $payment], ['upsert' => true]);
        }
        $Bulk->update(['_id' => 'sync'], ['$max' => compact('cursor', 'checked', 'size')], ['upsert' => true]);
        $this->Mongo->executeBulkWrite($this->collection, $Bulk);
    }

    private function since(int $cursor): array
    {
        $payments = [];
        $newest = null;
        $before = null;
        do {
            $Request = $this->Stellar->payments()->forAccount(self::IN)->order('desc')->limit(200);
            if ($before !== null) {
                $Request->cursor((string) $before);
            }
            $operations = $Request->execute()->getOperations();
            foreach ($operations as $Operation) {
                $position = (int) $Operation->getPagingToken();
                $newest ??= $position;
                if ($position === $cursor) {
                    return [$payments, $newest];
                }
                if ($position < $cursor || ($before !== null && $position >= $before)) {
                    throw new RuntimeException('Discontinuous TFM history');
                }
                $before = $position;
                $payment = self::fromOperation($Operation);
                if ($payment !== null) {
                    $payments[] = $payment;
                }
            }
        } while ($operations->count() > 0);

        throw new RuntimeException('Missing TFM history cursor');
    }

    public static function fromOperation(OperationResponse $Operation): ?array
    {
        if (!$Operation instanceof PaymentOperationResponse
            || $Operation->getOperationType() !== OperationType::PAYMENT
            || !$Operation->isTransactionSuccessful()
            || $Operation->getTo() !== self::IN
            || in_array($Operation->getFrom(), [self::MAIN, self::IN], true)
        ) {
            return null;
        }
        $Asset = $Operation->getAsset();
        if (!$Asset instanceof AssetTypeCreditAlphanum
            || $Asset->getCode() !== Eurmtl::EURMTL_CODE || $Asset->getIssuer() !== Eurmtl::ISSUER
        ) {
            return null;
        }

        // The low 12 bits of the Stellar operation ID are the 1-based operation number in the transaction.
        return self::record(
            $Operation->getCreatedAt(), $Operation->getFrom(), $Operation->getAmount(),
            $Operation->getTransactionHash(), (int) $Operation->getOperationId() % 4096,
            (int) $Operation->getPagingToken(),
        );
    }

    public static function archive(): array
    {
        $rows = file(__DIR__ . '/donations.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $payments = [];
        foreach (array_slice($rows, 1) as $row) {
            [$time, $source, $amount, $hash, $index] = str_getcsv($row, escape: '');
            $payments[] = self::record($time, $source, $amount, $hash, (int) $index, 0);
        }
        if (count($payments) !== self::ARCHIVE_COUNT) {
            throw new RuntimeException('Incomplete TFM seed');
        }
        return $payments;
    }

    private static function record(string $time, string $source, string $amount, string $hash, int $operation, int $position): array
    {
        $at = strtotime($time);
        $amount = PaymentTransactionBuilder::normalizeAmount($amount);
        if (!$at || !$amount || !BSN::validateStellarAccountIdFormat($source)
            || !preg_match('/^[a-f0-9]{64}$/D', $hash) || $operation < 1
        ) {
            throw new RuntimeException('Invalid TFM payment');
        }
        $url = 'https://stellar.expert/explorer/public/tx/' . $hash;
        return compact('at', 'source', 'amount', 'hash', 'operation', 'position', 'url');
    }

    public static function totals(array $payments, int $after = 0): array
    {
        $donors = [];
        $amount = '0.0000000';
        $count = 0;
        foreach ($payments as $payment) {
            if ($payment['at'] <= $after) {
                continue;
            }
            $id = $payment['source'];
            $donors[$id] ??= ['amount' => '0', 'count' => 0, 'last' => 0];
            $donors[$id]['amount'] = bcadd($donors[$id]['amount'], $payment['amount'], 7);
            $donors[$id]['last'] = max($donors[$id]['last'], $payment['at']);
            $donors[$id]['count']++;
            $amount = bcadd($amount, $payment['amount'], 7);
            $count++;
        }
        uasort($donors, static fn (array $a, array $b): int => bccomp($b['amount'], $a['amount'], 7));

        return compact('donors', 'amount', 'count');
    }
}
