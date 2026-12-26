<?php

declare(strict_types=1);

namespace Montelibero\BSN\Controllers;

use Montelibero\BSN\CurrentUser;
use Montelibero\BSN\EurmtlReport2Config as Eurmtl;
use Montelibero\BSN\PaymentTransactionBuilder;
use Montelibero\BSN\TFM\TfmCouncil;
use Montelibero\BSN\TFM\TfmDonations;
use Pecee\SimpleRouter\SimpleRouter;
use Soneso\StellarSDK\Asset;
use Symfony\Component\Translation\Translator;
use Throwable;
use Twig\Environment;

final class TfmController
{
    public function __construct(
        private readonly Environment $Twig,
        private readonly Translator $Translator,
        private readonly CurrentUser $CurrentUser,
        private readonly TfmDonations $Donations,
        private readonly TfmCouncil $Council,
        private readonly PaymentController $Payments,
        private readonly SignController $Sign,
    ) {
    }

    public function index(): ?string
    {
        SimpleRouter::response()->header('Cache-Control: private, no-store');
        SimpleRouter::response()->header('Referrer-Policy: no-referrer');
        if ($cleanup = $this->CurrentUser->getCurrentAccountCleanupUrl()) {
            SimpleRouter::response()->redirect($cleanup, 302);
            return null;
        }

        $source = $this->CurrentUser->getCurrentAccountId();
        $donation = null;
        $input = $_GET['amount'] ?? '100';
        if (isset($_GET['amount'])) {
            $amount = PaymentTransactionBuilder::normalizeAmount($input);
            if ($amount === null) {
                $donation = ['errors' => [$this->Translator->trans('tools_payment.errors.invalid_amount')]];
            } elseif ($source === null) {
                $return_to = '/tfm/?amount=' . rawurlencode(trim($input)) . '#donate';
                SimpleRouter::response()->redirect('/who_are_you?return_to=' . rawurlencode($return_to), 302);
                return null;
            } else {
                $donation = $this->prepareDonation($source, $amount);
            }
        }

        $now = time();
        $signer = $this->CurrentUser->getAccountId();
        $requested = $donation === null && ($_GET['council'] ?? '') === 'xdr';
        $refresh = $requested && $signer !== null;
        $history = $this->Donations->load($now, $refresh);
        $council = [];
        try {
            $council = $this->Council->review($history, $now, $signer, $refresh);
            if ($council['transaction'] ?? null) {
                $council['signing'] = $this->Sign->SignTransaction(
                    $council['transaction']['xdr'], null, $this->Translator->trans('tfm.update'),
                );
            }
        } catch (Throwable $Error) {
            error_log('TFM council unavailable: ' . $Error::class);
        }

        return $this->Twig->render('tfm.twig', [
            'history' => $history,
            'council' => $council,
            'requested' => $requested,
            'main' => TfmDonations::MAIN,
            'recipient' => TfmDonations::IN,
            'issuer' => Eurmtl::ISSUER,
            'source' => $source,
            'current_account_param' => $this->CurrentUser->getCurrentAccountRequestParam(),
            'input' => is_string($input) ? $input : '',
            'donation' => $donation,
        ]);
    }

    private function prepareDonation(string $source, string $amount): array
    {
        if (in_array($source, [TfmDonations::MAIN, TfmDonations::IN], true)) {
            return ['errors' => [$this->Translator->trans('tfm.internal')]];
        }
        try {
            $donation = $this->Payments->prepareCreditPayment(
                $source, TfmDonations::IN, Asset::createNonNativeAsset(Eurmtl::EURMTL_CODE, Eurmtl::ISSUER), $amount,
            );
            if (isset($donation['xdr'])) {
                $donation['amount'] = $amount;
                $donation['signing'] = $this->Sign->SignTransaction(
                    $donation['xdr'], null, $this->Translator->trans('tfm.donation'),
                );
            }
            return $donation;
        } catch (Throwable $Error) {
            error_log('TFM payment unavailable: ' . $Error::class);
            return ['errors' => [$this->Translator->trans('tools_payment.errors.transaction_failed')]];
        }
    }
}
