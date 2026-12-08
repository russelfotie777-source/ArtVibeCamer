<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Rules\CameroonPhone;
use App\Services\Payments\Drivers\ElgiopayGateway;
use App\Services\Payments\PaymentManager;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Pilotage de la tresorerie Elgiopay (soldes, portefeuilles, validation de
 * beneficiaire et retraits).
 *
 * Reserve exclusivement au super_admin via `can.do:canAdministrate` : un
 * retrait deplace des fonds reels hors du compte marchand.
 */
class TreasuryController extends Controller
{
    public function __construct(private readonly PaymentManager $payments) {}

    public function wallets(Request $request): JsonResponse
    {
        $gateway = $this->gateway();

        if ($gateway === null) {
            return $this->nonConfiguree();
        }

        $devise = $request->query('currency');
        $deviseStr = is_string($devise) && $devise !== '' ? strtoupper($devise) : null;

        return response()->json([
            'balance' => $gateway->balance($deviseStr ?? (string) config('payments.currency', 'XAF')),
            'wallets' => $gateway->wallets($deviseStr) ?? [],
        ]);
    }

    public function payouts(): JsonResponse
    {
        $gateway = $this->gateway();

        if ($gateway === null) {
            return $this->nonConfiguree();
        }

        $resultat = $gateway->listPayouts();

        if ($resultat === null) {
            return response()->json([
                'message' => 'Impossible de récupérer la liste des retraits Elgiopay.',
            ], 502);
        }

        return response()->json($resultat);
    }

    public function validateRecipient(Request $request): JsonResponse
    {
        $gateway = $this->gateway();

        if ($gateway === null) {
            return $this->nonConfiguree();
        }

        $donnees = $request->validate([
            'recipient' => ['required', 'string', 'max:20', new CameroonPhone],
        ]);

        $resultat = $gateway->validateRecipient($donnees['recipient']);

        if ($resultat === null) {
            return response()->json([
                'message' => 'Impossible de vérifier ce bénéficiaire pour le moment.',
            ], 502);
        }

        return response()->json(['data' => $resultat]);
    }

    public function storePayout(Request $request): JsonResponse
    {
        $gateway = $this->gateway();

        if ($gateway === null) {
            return $this->nonConfiguree();
        }

        $canal = strtoupper((string) $request->input('channel_code', ''));
        $estBancaire = $canal === 'BANK_XAF';

        $donnees = $request->validate([
            'amount' => ['required', 'integer', 'min:100'],
            'channel_code' => ['required', 'string', Rule::in(['MTN_CMR', 'ORANGE_CMR', 'BANK_XAF'])],
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_phone' => $estBancaire
                ? ['nullable', 'string', 'max:20']
                : ['required', 'string', 'max:20', new CameroonPhone],
            'recipient_email' => ['nullable', 'email:rfc', 'max:255'],
            'bank_account_number' => [$estBancaire ? 'required' : 'nullable', 'string', 'max:50'],
            'bank_name' => [$estBancaire ? 'required' : 'nullable', 'string', 'max:100'],
            'bank_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $reference = 'AVC-PO-'.Str::upper(Str::random(10));

        $resultat = $gateway->createPayout(
            montant: (int) $donnees['amount'],
            canal: $donnees['channel_code'],
            nomBeneficiaire: $donnees['recipient_name'],
            options: [
                'currency' => (string) config('payments.currency', 'XAF'),
                'recipient_phone' => $donnees['recipient_phone'] ?? null,
                'recipient_email' => $donnees['recipient_email'] ?? null,
                'bank_account_number' => $donnees['bank_account_number'] ?? null,
                'bank_name' => $donnees['bank_name'] ?? null,
                'bank_code' => $donnees['bank_code'] ?? null,
                'description' => $donnees['description'] ?? 'Retrait ArtVibeCamer',
                'reference' => $reference,
            ],
        );

        if (! $resultat['success']) {
            return response()->json([
                'message' => $resultat['message'] ?? 'Le retrait a été refusé par Elgiopay.',
            ], 422);
        }

        Audit::log(
            'treasury.payout_created',
            null,
            "Retrait {$reference} de {$donnees['amount']} FCFA via {$donnees['channel_code']}",
            [
                'reference' => $reference,
                'payout_id' => $resultat['data']['payout_id'] ?? null,
                'amount' => (int) $donnees['amount'],
                'channel_code' => $donnees['channel_code'],
                'recipient_name' => $donnees['recipient_name'],
            ],
        );

        return response()->json([
            'message' => 'Retrait initié avec succès.',
            'data' => $resultat['data'],
        ], 201);
    }

    private function gateway(): ?ElgiopayGateway
    {
        $driver = $this->payments->driver('elgiopay');

        if (! $driver instanceof ElgiopayGateway || ! $driver->isConfigured()) {
            return null;
        }

        return $driver;
    }

    private function nonConfiguree(): JsonResponse
    {
        return response()->json([
            'message' => 'La passerelle Elgiopay n\'est pas configurée sur cet environnement.',
        ], 503);
    }
}
