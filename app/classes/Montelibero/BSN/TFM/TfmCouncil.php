<?php

declare(strict_types=1);

namespace Montelibero\BSN\TFM;

use Montelibero\BSN\BSN;
use Montelibero\BSN\Controllers\MtlaController;
use Montelibero\BSN\CouncilSnapshot;
use Montelibero\BSN\CurrentUser;
use Montelibero\BSN\EurmtlReport2Config as Eurmtl;
use Montelibero\BSN\MongoCacheManager;
use RuntimeException;
use Soneso\StellarSDK\Responses\Account\AccountResponse;
use Soneso\StellarSDK\Responses\Operations\SetOptionsOperationResponse;
use Soneso\StellarSDK\StellarSDK;
use Throwable;

final class TfmCouncil
{
    private const CACHE_KEY = 'tfm.council';

    public function __construct(
        private readonly StellarSDK $Stellar,
        private readonly MongoCacheManager $Cache,
    ) {
    }

    public function mainForRefresh(CurrentUser $User, bool $manual): ?AccountResponse
    {
        $signer = $User->getAccountId();
        if ($signer === null) {
            return null;
        }
        $Main = $this->account(TfmDonations::MAIN);
        if ($manual && $User->getMemberLevel() >= 1) {
            return $Main;
        }
        return isset(self::composition($Main)['weights'][$signer]) ? $Main : null;
    }

    public function review(
        array $history,
        int $now,
        ?string $signer,
        bool $request_xdr,
        ?AccountResponse $Main = null,
    ): array
    {
        $donors = $history['year']['donors'];
        $inputs = $this->Cache->fetch(self::CACHE_KEY)['data'] ?? null;
        $stale = $history['stale'];
        $covered = isset($inputs['balance']) && !array_diff_key($donors, $inputs['nodes']);
        if (!$covered || (!$stale && ($Main || $request_xdr || $inputs['at'] < $history['checked']))) {
            try {
                $Main ??= $this->account(TfmDonations::MAIN);
                $Intake = $this->account(TfmDonations::IN);
                $balance = bcadd(
                    self::balance($Main, Eurmtl::EURMTL_CODE, Eurmtl::ISSUER),
                    self::balance($Intake, Eurmtl::EURMTL_CODE, Eurmtl::ISSUER),
                    7,
                );
                $accounts = [
                    TfmDonations::MAIN => self::composition($Main),
                    TfmDonations::IN => self::composition($Intake),
                ];
                $inputs = [
                    'at' => $now,
                    'balance' => $balance,
                    'accounts' => $accounts,
                    'nodes' => $this->loadDelegations(array_keys($donors)),
                ];
                $this->Cache->store(self::CACHE_KEY, $inputs, CouncilSnapshot::TTL);
            } catch (Throwable $Error) {
                error_log('TFM council refresh failed: ' . $Error::class);
                if (!$covered) {
                    return isset($accounts, $balance) ? compact('accounts', 'balance') + ['checked' => $now, 'stale' => true] : [];
                }
                $stale = true;
            }
        }

        $result = self::calculate($donors, $inputs['nodes'], $now);
        $accounts = $inputs['accounts'];
        $member = $signer !== null && isset($accounts[TfmDonations::MAIN]['weights'][$signer]);
        $changes = TfmCouncilUpdate::changes($accounts, $result['weights'], $result['threshold']);
        $can_update = $member && !$stale && $changes && $result['weights'];
        $transaction = null;
        $recent = false;
        if ($request_xdr && $can_update && $Main) {
            $recent = $this->recentChange($now);
            $transaction = TfmCouncilUpdate::build($Main, $changes, $result['threshold']);
        }

        return $result + compact('accounts', 'changes', 'stale', 'can_update', 'transaction', 'recent')
            + ['checked' => $inputs['at'], 'balance' => $inputs['balance']];
    }

    private function account(string $id): AccountResponse
    {
        $Account = $this->Stellar->requestAccount($id);
        if ($Account->getAccountId() !== $id) {
            throw new RuntimeException('Unexpected Horizon account');
        }
        return $Account;
    }

    private static function balance(AccountResponse $Account, string $code, string $issuer): string
    {
        foreach ($Account->getBalances() as $Balance) {
            if ($Balance->getAssetCode() === $code && $Balance->getAssetIssuer() === $issuer) {
                return $Balance->getBalance();
            }
        }
        return '0';
    }

    private function loadDelegations(array $addresses): array
    {
        $nodes = [];
        foreach ($addresses as $id) {
            while ($id !== null && !isset($nodes[$id])) {
                $Account = $this->account($id);
                $target = $Account->getData()->get('tfm_delegate');
                if ($target !== null && !BSN::validateStellarAccountIdFormat($target)) {
                    throw new RuntimeException('Invalid TFM delegation');
                }
                $corporate = bccomp(self::balance($Account, 'MTLAC', MtlaController::MTLA_ACCOUNT), '0', 7) > 0;
                $nodes[$id] = compact('target', 'corporate');
                $id = $target;
            }
        }
        return $nodes;
    }

    private static function composition(AccountResponse $Account): array
    {
        $weights = [];
        $master = null;
        foreach ($Account->getSigners() as $Signer) {
            if ($Signer->getType() !== 'ed25519_public_key') {
                throw new RuntimeException('Unsupported TFM signer type');
            }
            if ($Signer->getKey() === $Account->getAccountId()) {
                $master = $Signer->getWeight();
            } elseif ($Signer->getWeight() > 0) {
                $weights[$Signer->getKey()] = $Signer->getWeight();
            }
        }
        if ($master === null) {
            throw new RuntimeException('Missing TFM master weight');
        }
        arsort($weights);
        $Thresholds = $Account->getThresholds();
        $thresholds = [$Thresholds->getLowThreshold(), $Thresholds->getMedThreshold(), $Thresholds->getHighThreshold()];
        return compact('weights', 'thresholds', 'master') + ['total' => array_sum($weights) + $master];
    }

    public static function calculate(array $donors, array $nodes, int $now): array
    {
        $groups = [];
        $cycles = [];
        foreach ($donors as $source => $donor) {
            $id = $source;
            $path = [];
            while (true) {
                if (isset($path[$id])) {
                    $cycles[] = ['path' => [...array_keys($path), $id], 'amount' => $donor['amount']];
                    continue 2;
                }
                if (!isset($nodes[$id])) {
                    throw new RuntimeException('Incomplete TFM delegation chain');
                }
                $path[$id] = true;
                if ($nodes[$id]['target'] === null) {
                    break;
                }
                $id = $nodes[$id]['target'];
            }

            $groups[$id] ??= [
                'id' => $id, 'own' => '0', 'delegated' => '0', 'amount' => '0', 'last' => 0,
                'paths' => [], 'reasons' => [], 'weight' => 0,
            ];
            if ($id === $source) {
                $groups[$id]['own'] = $donor['amount'];
            } else {
                $groups[$id]['delegated'] = bcadd($groups[$id]['delegated'], $donor['amount'], 7);
                $groups[$id]['paths'][] = ['path' => array_keys($path), 'amount' => $donor['amount']];
            }
            $groups[$id]['amount'] = bcadd($groups[$id]['amount'], $donor['amount'], 7);
            $groups[$id]['last'] = max($groups[$id]['last'], $donor['last']);
        }

        uasort($groups, static fn (array $a, array $b): int =>
            bccomp($b['amount'], $a['amount'], 7) ?: $a['last'] <=> $b['last'] ?: strcmp($a['id'], $b['id'])
        );
        $weights = [];
        foreach ($groups as $id => $group) {
            if ($nodes[$id]['corporate']) {
                $groups[$id]['reasons'][] = 'corporate';
            }
            if ($group['last'] < $now - 90 * 86400) {
                $groups[$id]['reasons'][] = 'inactive';
            }
            if (bccomp($group['amount'], '120', 7) < 0) {
                $groups[$id]['reasons'][] = 'small';
            }
            if ($groups[$id]['reasons']) {
                continue;
            }
            if (count($weights) === 10) {
                $groups[$id]['reasons'][] = 'limit';
                continue;
            }
            for ($step = '120'; bccomp($group['amount'], $step, 7) >= 0; $step = bcmul($step, '2', 0)) {
                $groups[$id]['weight']++;
            }
            $weights[$id] = $groups[$id]['weight'];
        }
        $total = array_sum($weights);
        $threshold = intdiv(2 * $total + 2, 3);
        $unilateral = $weights && max($weights) >= $threshold;

        return compact('groups', 'cycles', 'weights', 'total', 'threshold', 'unilateral');
    }

    private function recentChange(int $now): ?bool
    {
        try {
            foreach ([TfmDonations::MAIN, TfmDonations::IN] as $id) {
                $Page = $this->Stellar->operations()->forAccount($id)->order('desc')->limit(100)->execute();
                while ($Page && $Page->getOperations()->count()) {
                    foreach ($Page->getOperations() as $Operation) {
                        if (strtotime($Operation->getCreatedAt()) <= $now - 7 * 86400) {
                            continue 3;
                        }
                        if ($Operation instanceof SetOptionsOperationResponse
                            && $Operation->isTransactionSuccessful() && $Operation->getSourceAccount() === $id
                            && ($Operation->getSignerWeight() !== null || $Operation->getMasterKeyWeight() !== null
                                || $Operation->getLowThreshold() !== null || $Operation->getMedThreshold() !== null
                                || $Operation->getHighThreshold() !== null)
                        ) {
                            return true;
                        }
                    }
                    $Page = $Page->getNextPage();
                }
            }
            return false;
        } catch (Throwable) {
            return null;
        }
    }
}
