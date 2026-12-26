<?php

declare(strict_types=1);

namespace Montelibero\BSN\TFM;

use Montelibero\BSN\PaymentTransactionBuilder;
use RuntimeException;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Responses\Account\AccountResponse;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrSignerKey;
use Soneso\StellarSDK\Xdr\XdrSignerKeyType;

final class TfmCouncilUpdate
{
    public static function changes(array $accounts, array $weights, int $threshold): array
    {
        if (!$weights) {
            return [];
        }
        if ($threshold < 1 || $threshold > 255 || isset($weights[TfmDonations::MAIN]) || isset($weights[TfmDonations::IN])) {
            throw new RuntimeException('Invalid TFM council');
        }
        $changes = [];
        foreach ([TfmDonations::MAIN, TfmDonations::IN] as $id) {
            $current = $accounts[$id];
            $signers = [];
            // Remove outgoing signers first, freeing their entries before adding new ones.
            foreach ($current['weights'] + $weights as $key => $_) {
                $old = $current['weights'][$key] ?? 0;
                $new = $weights[$key] ?? 0;
                if ($old !== $new) {
                    $signers[$key] = compact('old', 'new');
                }
            }
            $options = $current['master'] !== 0 || $current['thresholds'] !== [$threshold, $threshold, $threshold];
            if ($signers || $options) {
                $changes[$id] = compact('signers', 'options');
            }
        }
        return $changes;
    }

    public static function build(AccountResponse $Main, array $changes, int $threshold): array
    {
        $Builder = new TransactionBuilder($Main);
        $Builder->setMaxOperationFee(PaymentTransactionBuilder::MAX_OPERATION_FEE);
        foreach ($changes as $id => $change) {
            $signers = $change['signers'] ?: [null]; // Threshold or master weight only.
            foreach ($signers as $key => $diff) {
                $Operation = new SetOptionsOperationBuilder();
                if ($id !== TfmDonations::MAIN) {
                    $Operation->setSourceAccount($id);
                }
                if ($diff !== null) {
                    $Signer = new XdrSignerKey();
                    $Signer->setType(new XdrSignerKeyType(XdrSignerKeyType::ED25519));
                    $Signer->setEd25519(KeyPair::fromAccountId($key)->getPublicKey());
                    $Operation->setSigner($Signer, $diff['new']);
                }
                if ($key === array_key_last($signers) && $change['options']) {
                    $Operation->setMasterKeyWeight(0);
                    $Operation->setLowThreshold($threshold);
                    $Operation->setMediumThreshold($threshold);
                    $Operation->setHighThreshold($threshold);
                }
                $Builder->addOperation($Operation->build());
            }
        }
        $Transaction = $Builder->build();
        return [
            'xdr' => $Transaction->toEnvelopeXdrBase64(),
            'sequence' => (string) $Transaction->getSequenceNumber(),
            'fee' => PaymentTransactionBuilder::maxFeeXlm(count($Transaction->getOperations())),
            'operations' => count($Transaction->getOperations()),
        ];
    }
}
