<?php

namespace App\Services\Payments\Drivers;

use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\Payments\CadenceSortante;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentIntent;
use App\Services\Payments\PaymentStatus;
use App\Services\Payments\WebhookEvent;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Elgiopay — collecte Mobile Money (MTN / Orange), cartes bancaires et retraits.
 *
 * Parcours aligne sur la specification OpenAPI 3.1.0 :
 *  - Mobile Money : collecte asynchrone par channel_code (MTN_CMR, ORANGE_CMR)
 *    avec push USSD et confirmation par webhook signe HMAC-SHA256.
 *  - Carte bancaire : session widget Stripe Elements + 3D Secure renvoyant une
 *    URL de redirection securisee.
 *
 * L'URL de notification se configure dans le tableau de bord Elgiopay, et non
 * par requete : https://<domaine>/api/v1/webhooks/payments/elgiopay
 */
class ElgiopayGateway implements PaymentGateway
{
    /** Tolerance recommandee par Elgiopay sur l'horodatage de signature. */
    private const TOLERANCE_DEFAUT = 300;

    /** Plafond Mobile Money documente par Elgiopay (MOBILE_MONEY_MAX_AMOUNT). */
    private const PLAFOND_MOBILE_MONEY_DEFAUT = 500_000;

    /**
     * Statut HTTP de la derniere lecture de solde.
     *
     * `balance()` ne renvoie que null en cas d'echec, ce qui ne distingue pas
     * une cle refusee d'une passerelle injoignable. Le diagnostic a besoin de
     * cette nuance pour orienter vers la bonne cause, sans payer un appel de
     * plus pour l'obtenir.
     */
    private ?int $dernierStatut = null;

    public function __construct(private readonly array $config) {}

    public function dernierStatut(): ?int
    {
        return $this->dernierStatut;
    }

    public function name(): string
    {
        return 'elgiopay';
    }

    /**
     * C'est la cle retenue pour l'authentification qui compte : declarer
     * l'autre ne rend pas la passerelle utilisable, et PaymentManager doit le
     * voir avant le premier paiement plutot qu'au premier encaissement.
     */
    public function isConfigured(): bool
    {
        return filled($this->cleDAuthentification());
    }

    /**
     * Cle envoyee en jeton Bearer.
     *
     * La specification OpenAPI 3.1.0 utilise officiellement `pk_test_...` et
     * `pk_live_...` (mode `publique`). Le mode `secrete` reste disponible via
     * `ELGIOPAY_AUTH_KEY=secrete`.
     */
    public function cleDAuthentification(): string
    {
        return (string) match ($this->modeDAuthentification()) {
            'secrete' => $this->config['secret_key'] ?? '',
            default => $this->config['public_key'] ?? '',
        };
    }

    /** `publique` (defaut OpenAPI 3.1.0) ou `secrete`. */
    public function modeDAuthentification(): string
    {
        return ($this->config['auth_key'] ?? 'publique') === 'secrete'
            ? 'secrete'
            : 'publique';
    }

    /**
     * Environnement auquel une cle appartient, lu sur son prefixe.
     *
     * Une cle de bac a sable est refusee par l'hote de production, et
     * reciproquement. Le controle vit ici pour que le diagnostic et la
     * configuration lisent la meme regle.
     */
    public static function environnementDeLaCle(?string $cle): ?string
    {
        return match (true) {
            $cle === null => null,
            str_contains($cle, '_test_') => 'test',
            str_contains($cle, '_live_') => 'live',
            default => null,
        };
    }

    /** Environnement deduit de l'hote appele. */
    public static function environnementDeLHote(?string $url): ?string
    {
        return str_contains((string) $url, 'sandbox') ? 'test' : 'live';
    }

    // --- Encaissement ------------------------------------------------------

    public function initiate(Transaction $transaction): PaymentIntent
    {
        if ($transaction->payment_method === PaymentMethod::Card) {
            return $this->initierPaiementCarte($transaction);
        }

        $canal = $this->canalPourOperateur($transaction->payer_phone);

        if ($canal === null) {
            // Sans operateur identifie, la collecte partirait vers le mauvais
            // reseau et echouerait apres coup. Autant le dire tout de suite.
            return new PaymentIntent(
                status: TransactionStatus::Failed,
                failureReason: 'Ce numéro ne correspond ni à MTN Mobile Money ni à Orange Money.',
            );
        }

        $plafondMobileMoney = $this->plafondMobileMoney();

        if ($transaction->amount > $plafondMobileMoney) {
            $limiteFormatee = number_format($plafondMobileMoney, 0, ',', ' ');

            return new PaymentIntent(
                status: TransactionStatus::Failed,
                failureReason: "Le paiement Mobile Money est limité à {$limiteFormatee} FCFA par opération. Utilisez le paiement par carte bancaire ou fractionnez votre commande.",
            );
        }

        $reponse = $this->client()->post('/api/v1/payments', [
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'channel_code' => $canal,
            'customer_phone' => $this->msisdn($transaction->payer_phone),
            'customer_name' => $transaction->payer_name,
            'customer_email' => $transaction->payer_email,
            'reference' => $transaction->reference,
            'description' => $transaction->type->label().' — ArtVibeCamer',
            /*
             * Notre reference est repetee dans metadata : la notification
             * renvoie le meme objet que GET /payments/{id}, qui ne garantit
             * pas de porter `reference` au premier niveau. On peut ainsi
             * retrouver la transaction sans dependre uniquement de
             * l'identifiant Elgiopay.
             */
            'metadata' => ['reference' => $transaction->reference],
        ]);

        $corps = $reponse->json() ?? [];

        if ($reponse->failed() || ($corps['success'] ?? false) !== true) {
            Log::warning('Elgiopay : échec du lancement de la collecte', [
                'transaction' => $transaction->reference,
                'statut_http' => $reponse->status(),
                'message' => $corps['message'] ?? null,
            ]);

            return new PaymentIntent(
                status: TransactionStatus::Failed,
                failureReason: $this->messageErreur($corps),
                raw: $this->nettoyer($corps),
            );
        }

        $frais = $corps['amount']['fees'] ?? null;
        $net = $corps['amount']['net_amount'] ?? null;

        return new PaymentIntent(
            status: $this->versStatut($corps['status'] ?? 'pending'),
            providerReference: $corps['transaction_id'] ?? null,
            // Non nul pour les parcours par page hebergee (carte).
            redirectUrl: $corps['payment_url'] ?? null,
            instructions: $this->consignes($canal),
            fees: $this->entierOuNull($frais),
            netAmount: $this->entierOuNull($net),
            raw: $this->nettoyer($corps),
        );
    }

    /**
     * Cree une session hebergee de paiement par carte bancaire (Stripe Elements
     * + 3D Secure) via POST /api/v1/card-payment/sessions.
     *
     * L'URL obtenue est valable 30 minutes a usage unique, avec montant, devise
     * et reference figes cote serveur.
     */
    private function initierPaiementCarte(Transaction $transaction): PaymentIntent
    {
        $charge = array_filter([
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'reference' => $transaction->reference,
            'description' => $transaction->type->label().' — ArtVibeCamer',
            'customer_name' => $transaction->payer_name,
            'customer_email' => $transaction->payer_email,
        ], fn (mixed $v): bool => $v !== null && $v !== '');

        $reponse = $this->client()->post('/api/v1/card-payment/sessions', $charge);
        $corps = $reponse->json() ?? [];
        $widgetUrl = $corps['data']['widget_url'] ?? null;

        if ($reponse->failed() || ($corps['success'] ?? false) !== true || blank($widgetUrl)) {
            Log::warning('Elgiopay : echec de creation de session carte', [
                'transaction' => $transaction->reference,
                'statut_http' => $reponse->status(),
                'message' => $corps['message'] ?? null,
            ]);

            return new PaymentIntent(
                status: TransactionStatus::Failed,
                failureReason: $this->messageErreur($corps),
                raw: $this->nettoyer($corps),
            );
        }

        return new PaymentIntent(
            status: TransactionStatus::Processing,
            redirectUrl: (string) $widgetUrl,
            instructions: 'Finalisez le paiement par carte bancaire (Visa / Mastercard) sur la page sécurisée Elgiopay.',
            raw: $this->nettoyer($corps),
        );
    }

    /**
     * Elgiopay interroge lui-meme l'operateur quand la transaction est encore
     * en cours, donc une simple lecture suffit a obtenir l'etat reel.
     */
    public function verify(Transaction $transaction): PaymentStatus
    {
        if (blank($transaction->provider_reference)) {
            return new PaymentStatus(
                status: $transaction->status,
                failureReason: 'Aucune référence passerelle enregistrée.',
            );
        }

        $reponse = $this->client()
            ->get("/api/v1/payments/{$transaction->provider_reference}");

        if ($reponse->failed()) {
            // 404 compris : on ne conclut pas a l'echec sur une lecture ratee,
            // ce qui invaliderait un encaissement peut-etre abouti.
            Log::warning('Elgiopay : vérification impossible', [
                'transaction' => $transaction->reference,
                'statut_http' => $reponse->status(),
            ]);

            return new PaymentStatus(
                status: $transaction->status,
                providerReference: $transaction->provider_reference,
                failureReason: 'Passerelle injoignable.',
                raw: $this->nettoyer($reponse->json() ?? []),
            );
        }

        return $this->versPaymentStatus($reponse->json() ?? []);
    }

    /**
     * Solde du compte Elgiopay.
     *
     * L'argent encaisse ne part pas directement sur un compte Mobile Money :
     * il s'accumule ici, commission deduite, jusqu'a un retrait explicite.
     * `available` est ce qui est retirable maintenant, `pending` ce qui est
     * encaisse mais pas encore libere.
     *
     * Hors interface PaymentGateway : c'est une information de tresorerie,
     * pas une etape d'encaissement.
     *
     * @return array{currency: string, available: int, pending: int, total: int}|null
     */
    public function balance(string $devise = 'XAF'): ?array
    {
        $reponse = $this->client()->get('/api/v1/balance', ['currency' => $devise]);

        $this->dernierStatut = $reponse->status();

        if ($reponse->failed()) {
            Log::warning('Elgiopay : solde illisible', [
                'statut_http' => $reponse->status(),
            ]);

            return null;
        }

        /*
         * Deux formes coexistent. La documentation annonce un objet enveloppe
         * dans `data`, avec `pending_balance` et `total_balance` en nombres.
         * L'API renvoie en fait les champs au premier niveau, sous les noms
         * `reserved_balance` et `balance`, et en chaines decimales
         * (« 124500.00 »). Constate le 7 octobre 2026 sur le bac a sable.
         *
         * On lit les deux, pour ne pas casser le jour ou ils alignent l'un
         * sur l'autre.
         */
        $donnees = $reponse->json('data') ?? $reponse->json() ?? [];

        // Le franc CFA n'a pas de sous-unite : on ramene a l'entier.
        $entier = fn (mixed $v): int => (int) round((float) ($v ?? 0));

        return [
            'currency' => $donnees['currency'] ?? $devise,
            'available' => $entier($donnees['available_balance'] ?? null),
            'pending' => $entier($donnees['pending_balance'] ?? $donnees['reserved_balance'] ?? null),
            'total' => $entier($donnees['total_balance'] ?? $donnees['balance'] ?? null),
        ];
    }

    /**
     * Liste les portefeuilles actifs par pays et par devise (GET /api/v1/wallets).
     *
     * @return array<int, array{
     *     country: ?string,
     *     currency: string,
     *     balance: int|float,
     *     available_balance: int|float,
     *     reserved_balance: int|float,
     *     active: bool,
     *     channels: array<int, string>
     * }>|null
     */
    public function wallets(?string $devise = null): ?array
    {
        $parametres = $devise !== null ? ['currency' => $devise] : [];
        $reponse = $this->client()->get('/api/v1/wallets', $parametres);

        if ($reponse->failed()) {
            Log::warning('Elgiopay : lecture des portefeuilles impossible', [
                'statut_http' => $reponse->status(),
            ]);

            return null;
        }

        $liste = $reponse->json('data');

        return is_array($liste) ? $liste : null;
    }

    /**
     * Verifie qu'un numero de telephone peut recevoir un retrait avant de le
     * declencher (POST /api/v1/validate-recipient).
     *
     * La specification attend uniquement les 9 chiffres locaux, sans indicatif.
     *
     * @return array{destination: string, name: ?string, status: string}|null
     */
    public function validateRecipient(string $telephone): ?array
    {
        $local = $this->numeroLocal($telephone);

        if ($local === '') {
            return null;
        }

        $reponse = $this->client()->post('/api/v1/validate-recipient', [
            'recipient' => $local,
        ]);

        if ($reponse->failed() || ($reponse->json('success') ?? false) !== true) {
            Log::warning('Elgiopay : validation du beneficiaire impossible', [
                'statut_http' => $reponse->status(),
            ]);

            return null;
        }

        $donnees = $reponse->json('data');

        if (! is_array($donnees)) {
            return null;
        }

        return [
            'destination' => (string) ($donnees['destination'] ?? $local),
            'name' => isset($donnees['name']) ? (string) $donnees['name'] : null,
            'status' => (string) ($donnees['status'] ?? 'UNKNOWN'),
        ];
    }

    /**
     * Liste paginee des retraits effectues depuis le solde Elgiopay
     * (GET /api/v1/payouts).
     *
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}|null
     */
    public function listPayouts(): ?array
    {
        $reponse = $this->client()->get('/api/v1/payouts');

        if ($reponse->failed()) {
            Log::warning('Elgiopay : lecture des retraits impossible', [
                'statut_http' => $reponse->status(),
            ]);

            return null;
        }

        return [
            'data' => is_array($reponse->json('data')) ? $reponse->json('data') : [],
            'pagination' => is_array($reponse->json('pagination')) ? $reponse->json('pagination') : [],
        ];
    }

    /**
     * Statut courant d'un retrait (GET /api/v1/payouts/{payoutId}).
     *
     * @return array<string, mixed>|null
     */
    public function payoutStatus(string $payoutId): ?array
    {
        $reponse = $this->client()->get("/api/v1/payouts/{$payoutId}");

        if ($reponse->failed()) {
            return null;
        }

        $donnees = $reponse->json('data');

        return is_array($donnees) ? $donnees : null;
    }

    /**
     * Initie un retrait depuis le solde disponible (POST /api/v1/payouts).
     *
     * Supporte les canaux Mobile Money (MTN_CMR, ORANGE_CMR, plafonnes a
     * 500 000 FCFA) et les virements bancaires (BANK_XAF).
     *
     * @param  array{
     *     currency?: string,
     *     recipient_phone?: ?string,
     *     recipient_email?: ?string,
     *     bank_account_number?: ?string,
     *     bank_name?: ?string,
     *     bank_code?: ?string,
     *     description?: ?string,
     *     reference?: ?string
     * }  $options
     * @return array{success: bool, data: ?array<string, mixed>, message: ?string}
     */
    public function createPayout(
        int $montant,
        string $canal,
        string $nomBeneficiaire,
        array $options = [],
    ): array {
        $canalNormalise = strtoupper(trim($canal));
        $estMobileMoney = in_array($canalNormalise, ['MTN_CMR', 'ORANGE_CMR'], true);

        if ($estMobileMoney && $montant > $this->plafondMobileMoney()) {
            $limiteFormatee = number_format($this->plafondMobileMoney(), 0, ',', ' ');

            return [
                'success' => false,
                'data' => null,
                'message' => "Un retrait Mobile Money ne peut pas dépasser {$limiteFormatee} FCFA.",
            ];
        }

        $charge = array_filter([
            'amount' => $montant,
            'currency' => $options['currency'] ?? 'XAF',
            'channel_code' => $canalNormalise,
            'recipient_name' => $nomBeneficiaire,
            'recipient_phone' => isset($options['recipient_phone']) && filled($options['recipient_phone'])
                ? $this->msisdn($options['recipient_phone'])
                : null,
            'recipient_email' => $options['recipient_email'] ?? null,
            'bank_account_number' => $options['bank_account_number'] ?? null,
            'bank_name' => $options['bank_name'] ?? null,
            'bank_code' => $options['bank_code'] ?? null,
            'description' => $options['description'] ?? 'Retrait ArtVibeCamer',
            'reference' => $options['reference'] ?? null,
        ], fn (mixed $v): bool => $v !== null && $v !== '');

        $reponse = $this->client()->post('/api/v1/payouts', $charge);
        $corps = $reponse->json() ?? [];

        if ($reponse->failed() || ($corps['success'] ?? false) !== true) {
            Log::warning('Elgiopay : echec du retrait', [
                'canal' => $canalNormalise,
                'montant' => $montant,
                'statut_http' => $reponse->status(),
                'message' => $corps['message'] ?? null,
            ]);

            return [
                'success' => false,
                'data' => null,
                'message' => $this->messageErreur($corps),
            ];
        }

        return [
            'success' => true,
            'data' => is_array($corps['data'] ?? null) ? $corps['data'] : null,
            'message' => null,
        ];
    }

    // --- Notifications -----------------------------------------------------

    /**
     * Elgiopay signe chaque notification et rejoue celles qui n'obtiennent pas
     * de 2xx, jusqu'a huit fois sur environ 45 heures. La verification porte
     * donc sur trois points : signature valide, horodatage recent, et
     * identifiant d'evenement pour la deduplication en amont.
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        $charge = $request->all();
        $evenement = (string) ($charge['event'] ?? $request->header('X-Elgiopay-Event', ''));
        $donnees = (array) ($charge['data'] ?? []);

        return new WebhookEvent(
            signatureValid: $this->signatureValide($request),
            eventId: $charge['id'] ?? $request->header('X-Elgiopay-Event-Id'),
            transactionReference: $donnees['metadata']['reference'] ?? $donnees['reference'] ?? null,
            providerReference: $donnees['transaction_id'] ?? null,
            status: $this->statutPourEvenement($evenement, $donnees),
            payload: $this->nettoyer($charge),
        );
    }

    /**
     * HMAC-SHA256 de « {t}.{corps brut} ».
     *
     * Le corps doit etre lu tel qu'il est arrive : le reserialiser, ne
     * serait-ce qu'en changeant un espace, invalide la signature.
     */
    private function signatureValide(Request $request): bool
    {
        $secret = $this->config['webhook_secret'] ?? null;

        if (blank($secret)) {
            Log::warning('Elgiopay : ELGIOPAY_WEBHOOK_SECRET absent, notification refusée.');

            return false;
        }

        $entete = (string) $request->header('X-Elgiopay-Signature', '');
        $parties = [];

        foreach (explode(',', $entete) as $couple) {
            if (str_contains($couple, '=')) {
                [$cle, $valeur] = explode('=', trim($couple), 2);
                $parties[$cle] = $valeur;
            }
        }

        if (! isset($parties['t'], $parties['v1'])) {
            return false;
        }

        // Fenetre anti-rejeu : une notification capturee et renvoyee plus tard
        // ne doit pas pouvoir recrediter un paiement.
        $tolerance = (int) ($this->config['signature_tolerance'] ?? self::TOLERANCE_DEFAUT);

        if (abs(time() - (int) $parties['t']) > $tolerance) {
            Log::warning('Elgiopay : notification hors fenêtre temporelle, refusée.', [
                'ecart_secondes' => time() - (int) $parties['t'],
            ]);

            return false;
        }

        $attendu = hash_hmac(
            'sha256',
            $parties['t'].'.'.$request->getContent(),
            (string) $secret,
        );

        // Comparaison a temps constant : une comparaison naive laisserait
        // deviner la signature octet par octet.
        return hash_equals($attendu, (string) $parties['v1']);
    }

    /**
     * Seuls les evenements de paiement nous concernent. Les evenements de
     * versement, et la mise a disposition d'un code prepaye, sont acquittes
     * sans changer l'etat de la transaction.
     */
    private function statutPourEvenement(string $evenement, array $donnees): ?PaymentStatus
    {
        return match ($evenement) {
            'payment.completed', 'payment.failed' => $this->versPaymentStatus($donnees),
            default => null,
        };
    }

    // --- Correspondances ---------------------------------------------------

    private function versPaymentStatus(array $donnees): PaymentStatus
    {
        $montant = $donnees['amount']['total'] ?? null;
        $frais = $donnees['amount']['fees'] ?? null;
        $net = $donnees['amount']['net_amount'] ?? null;
        $methode = $donnees['payment']['method'] ?? null;

        return new PaymentStatus(
            status: $this->versStatut((string) ($donnees['status'] ?? '')),
            providerReference: $donnees['transaction_id'] ?? null,
            // Reconnait les codes canaux OpenAPI 3.1.0 (MTN_CMR, ORANGE_CMR)
            // ainsi que les libelles historiques pour une transition sans casse.
            method: match (strtolower((string) $methode)) {
                'mtn_cmr', 'mtn_mobile_money' => PaymentMethod::MtnMomo,
                'orange_cmr', 'orange_money' => PaymentMethod::OrangeMoney,
                'card' => PaymentMethod::Card,
                default => null,
            },
            payerPhone: $donnees['customer']['phone'] ?? null,
            amount: $this->entierOuNull($montant),
            fees: $this->entierOuNull($frais),
            netAmount: $this->entierOuNull($net),
            failureReason: $this->motifEchec($donnees),
            raw: $this->nettoyer($donnees),
        );
    }

    /**
     * Montant tel qu'Elgiopay le renvoie, ramene a l'entier.
     *
     * Sur un paiement echoue ils envoient `[]` la ou la documentation annonce
     * un nombre — constate en production le 11 octobre sur `amount.fees` et
     * `amount.net_amount`. Un tableau converti en entier vaut 0, ce qui
     * inscrirait une commission de zero franc la ou il n'y en a aucune.
     */
    private function entierOuNull(mixed $valeur): ?int
    {
        return is_numeric($valeur) ? (int) round((float) $valeur) : null;
    }

    private function versStatut(string $statut): TransactionStatus
    {
        return match (strtolower($statut)) {
            'completed', 'success', 'successful' => TransactionStatus::Succeeded,
            'failed', 'declined' => TransactionStatus::Failed,
            'cancelled', 'canceled' => TransactionStatus::Cancelled,
            // pending, processing, et tout etat inconnu : on attend, on ne
            // conclut pas.
            default => TransactionStatus::Processing,
        };
    }

    /**
     * Les codes du bac a sable vivent dans la plage 9200, pour ne jamais etre
     * confondus avec une erreur reelle d'operateur.
     */
    private function motifEchec(array $donnees): ?string
    {
        $code = $donnees['error_code'] ?? null;

        if ($code !== null && (int) $code !== 0) {
            return match ((int) $code) {
                9201 => 'Le paiement a été refusé sur le téléphone du payeur.',
                9202 => 'Solde insuffisant sur le compte Mobile Money.',
                9203 => 'Le paiement n\'a pas été validé à temps.',
                9204 => 'La transaction a échoué chez l\'opérateur.',
                default => $donnees['message'] ?? "Le paiement a échoué (code {$code}).",
            };
        }

        return $this->traduireMotif(
            $donnees['failure_reason'] ?? $donnees['message'] ?? null
        );
    }

    /**
     * Motif d'echec en clair, pour le payeur.
     *
     * Le bac a sable renvoyait un `error_code` numerique ; la production, elle,
     * ne renvoie ni code ni `message` mais une phrase anglaise dans
     * `failure_reason` — constate le 11 octobre. Faute de la lire, l'ecran de
     * suivi n'affichait aucune raison, et un payeur au solde insuffisant
     * relancait indefiniment sans comprendre.
     *
     * On reconnait la cause sur des mots-cles plutot que sur la phrase
     * entiere : leur formulation peut changer sans prevenir, le vocabulaire
     * beaucoup moins.
     */
    private function traduireMotif(?string $motif): ?string
    {
        if (blank($motif)) {
            return null;
        }

        $normalise = mb_strtolower($motif);

        $causes = [
            /*
             * « does not have enough funds » : formulation reellement renvoyee
             * en production le 11 octobre. Un motif construit sur « not
             * enough » seul la manquait, l'anglais intercalant « have ».
             */
            'solde' => ['insufficient', 'enough fund', 'enough money', 'enough balance', 'not enough', 'balance too low'],
            'refus' => ['did not approve', 'declined', 'rejected', 'cancelled by', 'canceled by'],
            'delai' => ['timeout', 'timed out', 'expired', 'in time'],
            'plafond' => ['limit', 'exceed'],
            'numero' => ['not registered', 'subscriber', 'invalid number', 'wrong number', 'not found'],
        ];

        foreach ($causes as $cause => $indices) {
            foreach ($indices as $indice) {
                if (str_contains($normalise, $indice)) {
                    return match ($cause) {
                        'solde' => 'Solde insuffisant sur votre compte Mobile Money. Rechargez-le, puis relancez le paiement.',
                        'refus' => 'La demande n\'a pas été validée sur le téléphone. Relancez le paiement et saisissez votre code secret.',
                        'delai' => 'La demande a expiré avant d\'être validée. Relancez le paiement et validez-la sans attendre.',
                        'plafond' => 'Le plafond de votre compte Mobile Money est atteint. Contactez votre opérateur ou réessayez plus tard.',
                        'numero' => 'Ce numéro n\'est pas inscrit au service Mobile Money. Vérifiez-le et relancez le paiement.',
                    };
                }
            }
        }

        /*
         * Cause inconnue : on la consigne pour pouvoir l'ajouter au tableau
         * ci-dessus, et on sert au payeur une phrase francaise plutot que
         * l'anglais brut de la passerelle.
         */
        Log::info('Elgiopay : motif d\'echec non traduit', ['motif' => $motif]);

        return 'Le paiement n\'a pas abouti chez l\'opérateur. Relancez-le dans un instant.';
    }

    /**
     * Retourne le code canal OpenAPI 3.1.0 correspondant a l'operateur du numero.
     */
    private function canalPourOperateur(?string $telephone): ?string
    {
        if ($telephone === null) {
            return null;
        }

        return match (PaymentMethod::fromCameroonPhone($telephone)) {
            PaymentMethod::MtnMomo => 'MTN_CMR',
            PaymentMethod::OrangeMoney => 'ORANGE_CMR',
            default => null,
        };
    }

    private function plafondMobileMoney(): int
    {
        return (int) ($this->config['mobile_money_max_amount'] ?? self::PLAFOND_MOBILE_MONEY_DEFAUT);
    }

    private function consignes(string $canal): string
    {
        $operateur = $canal === 'ORANGE_CMR' ? 'Orange Money' : 'MTN Mobile Money';

        return "Une demande de paiement {$operateur} vient d'être envoyée sur votre téléphone. "
            .'Saisissez votre code secret pour la valider.';
    }

    // --- Transport ---------------------------------------------------------

    private function client(): PendingRequest
    {
        // Attend son tour avant chaque appel : la passerelle est un service
        // partage, la saturer degrade le service de tous ses clients.
        $this->cadence()->attendreSonTour();

        return Http::baseUrl(rtrim((string) $this->config['base_url'], '/'))
            ->withToken($this->cleDAuthentification())
            ->acceptJson()
            ->timeout(30)
            /*
             * On ne reessaie que ce qui a une chance d'aboutir : coupure
             * reseau, panne passagere, ou plafond atteint chez eux. Rejouer
             * une cle refusee ou une requete malformee triple la charge sans
             * jamais changer le resultat.
             */
            ->retry(2, 1000, function (\Throwable $e) {
                if (! $e instanceof RequestException) {
                    return true; // coupure reseau
                }

                $statut = $e->response->status();

                return $statut === 429 || $statut >= 500;
            }, throw: false);
    }

    private function cadence(): CadenceSortante
    {
        return new CadenceSortante(
            'elgiopay',
            (int) ($this->config['requetes_par_seconde'] ?? 4),
        );
    }

    /** Elgiopay attend un numero au format international E.164 (+237...). */
    private function msisdn(?string $telephone): string
    {
        $chiffres = preg_replace('/\D/', '', (string) $telephone) ?? '';
        $avecIndicatif = str_starts_with($chiffres, '237') ? $chiffres : '237'.$chiffres;

        return '+'.$avecIndicatif;
    }

    /** Chiffres locaux sans indicatif pays (requis par POST /validate-recipient). */
    private function numeroLocal(?string $telephone): string
    {
        $chiffres = preg_replace('/\D/', '', (string) $telephone) ?? '';

        return str_starts_with($chiffres, '237') ? substr($chiffres, 3) : $chiffres;
    }

    private function messageErreur(array $corps): string
    {
        if (isset($corps['errors']) && is_array($corps['errors'])) {
            $premier = reset($corps['errors']);

            if (is_array($premier) && isset($premier[0])) {
                return (string) $premier[0];
            }
        }

        return $corps['message']
            ?? "Le paiement n'a pas pu être lancé. Réessayez dans un instant.";
    }

    /** Aucun identifiant d'API ne doit finir dans transactions.metadata. */
    private function nettoyer(array $charge): array
    {
        return collect($charge)
            ->except([
                'api_key', 'apikey', 'secret_key', 'public_key',
                'secret', 'token', 'authorization',
            ])
            ->all();
    }
}
