<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Enums\UserRole;
use App\Enums\VoteStatus;
use App\Models\ActivityLog;
use App\Models\PaymentWebhook;
use App\Models\Transaction;
use App\Models\Vote;
use App\Services\Payments\Drivers\ElgiopayGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Integration Elgiopay.
 *
 * Les tests portent sur ce qui coute de l'argent en cas de regression :
 * l'authenticite des notifications, et la correspondance entre les etats de
 * la passerelle et les notres. Aucun appel reseau n'est effectue.
 */
class ElgiopayTest extends TestCase
{
    use RefreshDatabase, TestSupport;

    private const SECRET = 'whsec_test_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payments.driver' => 'elgiopay',
            'payments.drivers.elgiopay.base_url' => 'https://sandbox-api.elgiopay.com',
            'payments.drivers.elgiopay.secret_key' => 'sk_test_exemple',
            'payments.drivers.elgiopay.public_key' => 'pk_test_exemple',
            // Fixe explicitement : sans cela, la suite suivrait le reglage du
            // poste et changerait de resultat d'une machine a l'autre.
            'payments.drivers.elgiopay.auth_key' => 'publique',
            'payments.drivers.elgiopay.webhook_secret' => self::SECRET,
        ]);
    }

    /** Collecte acceptee : la transaction reste en attente du payeur. */
    private function collecteAcceptee(string $identifiant = 'TXN_ABC123'): void
    {
        Http::fake([
            '*/api/v1/payments' => Http::response([
                'success' => true,
                'transaction_id' => $identifiant,
                'status' => 'pending',
                'payment_url' => null,
                'message' => 'Payment initiated successfully',
            ], 201),
        ]);
    }

    /** Lance un achat de votes et renvoie la transaction creee. */
    private function acheterDesVotes(int $quantite = 10, string $telephone = '677000000'): Transaction
    {
        $category = $this->makeCategory();
        $candidate = $this->makeCandidate($category);

        $this->postJson("/api/v1/candidates/{$candidate->slug}/votes", [
            'quantity' => $quantite,
            'voter_phone' => $telephone,
        ])->assertCreated();

        return Transaction::firstOrFail();
    }

    private function notifier(
        array $donnees,
        string $evenement = 'payment.completed',
        string $identifiant = 'evt_1',
        ?int $horodatage = null,
        ?string $signature = null,
    ) {
        $corps = json_encode([
            'id' => $identifiant,
            'event' => $evenement,
            'created' => $horodatage ?? time(),
            'data' => $donnees,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $t = $horodatage ?? time();
        $v1 = $signature ?? hash_hmac('sha256', "{$t}.{$corps}", self::SECRET);

        return $this->call(
            'POST',
            '/api/v1/webhooks/payments/elgiopay',
            [], [], [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_ELGIOPAY_SIGNATURE' => "t={$t},v1={$v1}",
                'HTTP_X_ELGIOPAY_EVENT' => $evenement,
                'HTTP_X_ELGIOPAY_EVENT_ID' => $identifiant,
            ],
            $corps,
        );
    }

    private function paiementReussi(string $identifiant = 'TXN_ABC123'): array
    {
        return [
            'transaction_id' => $identifiant,
            'type' => 'CHARGE',
            'status' => 'completed',
            'amount' => ['total' => 1000, 'currency' => 'XAF', 'fees' => 30, 'net_amount' => 970],
            'payment' => ['method' => 'MTN_CMR'],
            'customer' => ['phone' => '+237677000000'],
            'metadata' => [],
        ];
    }

    // --- Lancement de la collecte -----------------------------------------

    public function test_la_collecte_part_avec_l_operateur_deduit_du_numero(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        Http::assertSent(function ($requete) use ($transaction) {
            $corps = $requete->data();

            return str_ends_with($requete->url(), '/api/v1/payments')
                && $requete->hasHeader('Authorization', 'Bearer pk_test_exemple')
                && $corps['amount'] === $transaction->amount
                && $corps['currency'] === 'XAF'
                // 677 est un prefixe MTN -> code canal OpenAPI 3.1.0 MTN_CMR.
                && $corps['channel_code'] === 'MTN_CMR'
                && $corps['customer_phone'] === '+237677000000'
                // Notre reference voyage aussi dans metadata, pour pouvoir
                // retrouver la transaction sans l'identifiant Elgiopay.
                && $corps['metadata']['reference'] === $transaction->reference;
        });

        $this->assertSame(TransactionStatus::Processing, $transaction->status);
        $this->assertSame('TXN_ABC123', $transaction->provider_reference);
        $this->assertSame(0, Vote::firstOrFail()->candidate->votes_count);
    }

    /**
     * La specification OpenAPI 3.1.0 authentifie les appels Bearer via la cle
     * publique (`pk_test_` / `pk_live_`).
     */
    public function test_la_cle_publique_authentifie_par_defaut(): void
    {
        $this->collecteAcceptee();
        $this->acheterDesVotes();

        Http::assertSent(
            fn ($requete) => $requete->hasHeader('Authorization', 'Bearer pk_test_exemple'),
        );
    }

    /** Le mode cle secrete reste disponible quand la configuration le demande. */
    public function test_la_cle_secrete_authentifie_quand_la_configuration_le_demande(): void
    {
        config([
            'payments.drivers.elgiopay.secret_key' => 'sk_test_exemple',
            'payments.drivers.elgiopay.auth_key' => 'secrete',
        ]);

        $this->collecteAcceptee();
        $this->acheterDesVotes();

        Http::assertSent(
            fn ($requete) => $requete->hasHeader('Authorization', 'Bearer sk_test_exemple'),
        );
    }

    /**
     * Orange represente la moitie des payeurs. Les deux reseaux ne portent pas
     * le meme code canal chez Elgiopay, et une collecte adressee au mauvais
     * reseau echoue chez l'operateur, bien apres notre reponse au candidat.
     */
    public function test_un_numero_orange_part_sur_le_reseau_orange(): void
    {
        $this->collecteAcceptee();
        $this->acheterDesVotes(telephone: '699000000');

        Http::assertSent(function ($requete) {
            $corps = $requete->data();

            return str_ends_with($requete->url(), '/api/v1/payments')
                // 699 est un prefixe Orange -> code canal OpenAPI 3.1.0 ORANGE_CMR.
                && $corps['channel_code'] === 'ORANGE_CMR'
                && $corps['customer_phone'] === '+237699000000';
        });
    }

    /**
     * Le chemin de retour compte autant que l'aller : c'est l'operateur
     * enregistre sur la transaction qui alimente la reconciliation et les
     * recettes par reseau. Les deux formats (ORANGE_CMR et orange_money)
     * doivent etre reconnus.
     */
    public function test_une_notification_orange_enregistre_le_bon_operateur(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes(10, '699000000');

        $this->notifier([
            ...$this->paiementReussi(),
            'payment' => ['method' => 'ORANGE_CMR'],
            'customer' => ['phone' => '+237699000000'],
        ])->assertOk();

        $fraiche = $transaction->fresh();

        $this->assertSame(TransactionStatus::Succeeded, $fraiche->status);
        $this->assertSame(PaymentMethod::OrangeMoney, $fraiche->payment_method);
    }

    public function test_le_plafond_mobile_money_de_500000_est_respecte(): void
    {
        Http::fake();

        $category = $this->makeCategory(['vote_price' => 1000]);
        $candidate = $this->makeCandidate($category);

        // 600 voix * 1000 FCFA = 600 000 FCFA > plafond Mobile Money (500 000 FCFA).
        $this->postJson("/api/v1/candidates/{$candidate->slug}/votes", [
            'quantity' => 600,
            'voter_phone' => '677000000',
        ])->assertCreated();

        Http::assertNothingSent();

        $transaction = Transaction::firstOrFail();
        $this->assertSame(TransactionStatus::Failed, $transaction->status);
        $this->assertStringContainsString('500 000 FCFA', (string) $transaction->failure_reason);
    }

    public function test_un_refus_de_la_passerelle_fait_echouer_le_paiement(): void
    {
        Http::fake([
            '*/api/v1/payments' => Http::response([
                'error' => 'Validation failed',
                'message' => 'The given data was invalid',
                'errors' => ['amount' => ['The amount field is required.']],
            ], 422),
        ]);

        $this->acheterDesVotes();

        $this->assertSame(TransactionStatus::Failed, Transaction::firstOrFail()->status);
        $this->assertSame(VoteStatus::Failed, Vote::firstOrFail()->status);
    }

    // --- Notifications -----------------------------------------------------

    public function test_une_notification_signee_credite_les_voix(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes(10);

        $this->notifier($this->paiementReussi())->assertOk();

        $this->assertSame(TransactionStatus::Succeeded, $transaction->fresh()->status);
        $this->assertSame(VoteStatus::Confirmed, Vote::firstOrFail()->status);
        $this->assertSame(10, Vote::firstOrFail()->candidate->votes_count);
    }

    public function test_une_signature_invalide_est_refusee(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        // Repond 200 pour ne pas declencher de rejeu, mais ne traite rien.
        $this->notifier($this->paiementReussi(), signature: str_repeat('0', 64))
            ->assertOk();

        $this->assertSame(TransactionStatus::Processing, $transaction->fresh()->status);
        $this->assertSame(0, Vote::firstOrFail()->candidate->votes_count);

        $trace = PaymentWebhook::firstOrFail();
        $this->assertFalse($trace->signature_valid);
        $this->assertNull($trace->processed_at);
    }

    public function test_une_notification_rejouee_hors_fenetre_est_refusee(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        // Notification authentique capturee puis renvoyee une heure plus tard.
        $this->notifier($this->paiementReussi(), horodatage: time() - 3600)
            ->assertOk();

        $this->assertSame(TransactionStatus::Processing, $transaction->fresh()->status);
        $this->assertSame(0, Vote::firstOrFail()->candidate->votes_count);
        $this->assertFalse(PaymentWebhook::firstOrFail()->signature_valid);
    }

    public function test_le_rejeu_d_un_meme_evenement_ne_recompte_pas_les_voix(): void
    {
        $this->collecteAcceptee();
        $this->acheterDesVotes(25);

        // Elgiopay rejoue jusqu'a huit fois tant qu'il n'a pas de 2xx.
        foreach (range(1, 4) as $ignored) {
            $this->notifier($this->paiementReussi(), identifiant: 'evt_identique')
                ->assertOk();
        }

        $this->assertSame(25, Vote::firstOrFail()->candidate->votes_count);
        $this->assertDatabaseCount('payment_webhooks', 1);
    }

    /**
     * En production, Elgiopay n'envoie ni `error_code` ni `message` : la cause
     * tient dans une phrase anglaise, sous `failure_reason`. Sans traduction,
     * l'ecran de suivi restait muet et le payeur relancait sans comprendre
     * qu'il devait d'abord recharger son compte.
     */
    public function test_un_solde_insuffisant_est_annonce_en_clair_au_payeur(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        $this->notifier(
            [
                ...$this->paiementReussi(),
                'status' => 'failed',
                // Formulation exacte renvoyee par Elgiopay en production.
                'failure_reason' => 'The customer does not have enough funds to complete this payment.',
            ],
            evenement: 'payment.failed',
        )->assertOk();

        $motif = (string) $transaction->fresh()->failure_reason;

        $this->assertStringContainsString('Solde insuffisant', $motif);
        // Le payeur doit savoir quoi faire, pas seulement ce qui a echoue.
        $this->assertStringContainsString('Rechargez', $motif);
    }

    public function test_un_echec_notifie_n_octroie_aucune_voix(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        $this->notifier(
            [...$this->paiementReussi(), 'status' => 'failed', 'error_code' => 9202],
            evenement: 'payment.failed',
        )->assertOk();

        $fraiche = $transaction->fresh();

        $this->assertSame(TransactionStatus::Failed, $fraiche->status);
        $this->assertSame(
            'Solde insuffisant sur le compte Mobile Money.',
            $fraiche->failure_reason,
        );
        $this->assertSame(0, Vote::firstOrFail()->candidate->votes_count);
    }

    public function test_un_evenement_hors_paiement_est_acquitte_sans_effet(): void
    {
        $this->collecteAcceptee();
        $transaction = $this->acheterDesVotes();

        // Elgiopay annonce aussi ses versements : rien a faire de notre cote.
        $this->notifier(
            ['payout_id' => 'POabc', 'status' => 'completed'],
            evenement: 'payout.completed',
        )->assertOk();

        $this->assertSame(TransactionStatus::Processing, $transaction->fresh()->status);
        $this->assertNotNull(PaymentWebhook::firstOrFail()->processed_at);
    }

    public function test_une_notification_pour_une_transaction_inconnue_est_tracee(): void
    {
        $this->notifier($this->paiementReussi('TXN_INCONNUE'))->assertOk();

        $trace = PaymentWebhook::firstOrFail();

        $this->assertTrue($trace->signature_valid);
        $this->assertNull($trace->processed_at);
        $this->assertSame('Transaction introuvable.', $trace->error);
    }

    // --- Tresorerie --------------------------------------------------------

    public function test_le_solde_du_compte_est_lisible(): void
    {
        Http::fake([
            '*/api/v1/balance*' => Http::response([
                'success' => true,
                'data' => [
                    'currency' => 'XAF',
                    'available_balance' => 124500,
                    'pending_balance' => 5000,
                    'total_balance' => 129500,
                ],
            ]),
        ]);

        $solde = (new ElgiopayGateway(
            config('payments.drivers.elgiopay')
        ))->balance('XAF');

        $this->assertSame(
            ['currency' => 'XAF', 'available' => 124500, 'pending' => 5000, 'total' => 129500],
            $solde,
        );
    }

    public function test_le_solde_est_lu_dans_la_forme_reellement_renvoyee(): void
    {
        /*
         * Leur documentation annonce un objet enveloppe dans `data`, avec
         * `pending_balance` et `total_balance` en nombres. L'API renvoie en
         * fait les champs au premier niveau, sous `reserved_balance` et
         * `balance`, et en chaines decimales. Constate le 7 octobre 2026.
         */
        Http::fake([
            '*/api/v1/balance*' => Http::response([
                'balance' => '78400.00',
                'currency' => 'XAF',
                'available_balance' => '78400.00',
                'reserved_balance' => '0.00',
            ]),
        ]);

        $solde = (new ElgiopayGateway(
            config('payments.drivers.elgiopay')
        ))->balance('XAF');

        // Le franc CFA n'a pas de sous-unite : les decimales sont ramenees.
        $this->assertSame(
            ['currency' => 'XAF', 'available' => 78400, 'pending' => 0, 'total' => 78400],
            $solde,
        );
    }

    public function test_une_cle_refusee_rend_le_solde_illisible(): void
    {
        // Le diagnostic s'appuie dessus pour distinguer une cle invalide d'un
        // paiement refuse, qui s'afficheraient autrement tous deux en echec.
        Http::fake([
            '*/api/v1/balance*' => Http::response([
                'error' => 'API key required',
            ], 401),
        ]);

        $this->assertNull(
            (new ElgiopayGateway(
                config('payments.drivers.elgiopay')
            ))->balance('XAF'),
        );
    }

    // --- Paiement par carte bancaire (widget Stripe / 3DS) -----------------

    public function test_un_vote_par_carte_cree_une_session_widget_et_credite_apres_webhook(): void
    {
        Http::fake([
            '*/api/v1/card-payment/sessions' => Http::response([
                'success' => true,
                'data' => [
                    'widget_url' => 'https://api.elgiopay.com/api/v1/widget/card-payment/session?token=tok_123',
                    'expires_at' => '2026-12-08T10:30:00+00:00',
                ],
            ], 201),
        ]);

        $category = $this->makeCategory();
        $candidate = $this->makeCandidate($category);

        // Un membre de la diaspora vote par carte sans numero camerounais.
        $reponse = $this->postJson("/api/v1/candidates/{$candidate->slug}/votes", [
            'quantity' => 20,
            'payment_method' => 'card',
            'voter_name' => 'Marie Tchana',
            'voter_email' => 'marie@example.com',
        ])->assertCreated();

        $reponse->assertJsonPath(
            'payment.redirect_url',
            'https://api.elgiopay.com/api/v1/widget/card-payment/session?token=tok_123',
        );

        $transaction = Transaction::firstOrFail();
        $this->assertSame(PaymentMethod::Card, $transaction->payment_method);

        Http::assertSent(function ($requete) use ($transaction) {
            $corps = $requete->data();

            return str_ends_with($requete->url(), '/api/v1/card-payment/sessions')
                && $corps['amount'] === $transaction->amount
                && $corps['currency'] === 'XAF'
                && $corps['reference'] === $transaction->reference
                && $corps['customer_name'] === 'Marie Tchana'
                && $corps['customer_email'] === 'marie@example.com';
        });

        // Confirmation via webhook portant la reference au premier niveau.
        $this->notifier([
            'transaction_id' => 'CARD_ABCDEF123456',
            'status' => 'completed',
            'reference' => $transaction->reference,
            'amount' => ['total' => 2000, 'currency' => 'XAF', 'fees' => 50, 'net_amount' => 1950],
            'payment' => ['method' => 'card'],
        ], identifiant: 'evt_card_1')->assertOk();

        $fraiche = $transaction->fresh();
        $this->assertSame(TransactionStatus::Succeeded, $fraiche->status);
        $this->assertSame(PaymentMethod::Card, $fraiche->payment_method);
        $this->assertSame(20, $candidate->fresh()->votes_count);
    }

    // --- Tresorerie, validation beneficiaire et retraits (super_admin) -----

    public function test_la_tresorerie_est_reservee_au_super_administrateur(): void
    {
        Http::fake([
            '*/api/v1/balance*' => Http::response([
                'balance' => 129500,
                'currency' => 'XAF',
                'available_balance' => 124500,
                'reserved_balance' => 5000,
            ]),
            '*/api/v1/wallets*' => Http::response([
                'success' => true,
                'data' => [
                    [
                        'country' => 'CMR',
                        'currency' => 'XAF',
                        'balance' => 129500,
                        'available_balance' => 124500,
                        'reserved_balance' => 5000,
                        'active' => true,
                        'channels' => ['MTN_CMR', 'ORANGE_CMR'],
                    ],
                ],
            ]),
        ]);

        // Un admin standard ne doit pas pouvoir acceder aux retraits ni aux soldes.
        Sanctum::actingAs($this->makeUser(UserRole::Admin));
        $this->getJson('/api/v1/admin/treasury/wallets')->assertForbidden();

        // Le super administrateur y accede.
        Sanctum::actingAs($this->makeUser(UserRole::SuperAdmin));
        $this->getJson('/api/v1/admin/treasury/wallets')
            ->assertOk()
            ->assertJsonPath('balance.available', 124500)
            ->assertJsonPath('wallets.0.country', 'CMR');
    }

    public function test_la_validation_d_un_beneficiaire_envoie_le_numero_local_sans_indicatif(): void
    {
        Http::fake([
            '*/api/v1/validate-recipient' => Http::response([
                'success' => true,
                'data' => [
                    'destination' => '237677112233',
                    'name' => 'Jane Doe',
                    'status' => 'VERIFIED',
                ],
            ]),
        ]);

        Sanctum::actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->postJson('/api/v1/admin/treasury/validate-recipient', [
            'recipient' => '+237 677 11 22 33',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Jane Doe')
            ->assertJsonPath('data.status', 'VERIFIED');

        Http::assertSent(fn ($requete) => str_ends_with($requete->url(), '/api/v1/validate-recipient')
            && $requete->data()['recipient'] === '677112233');
    }

    public function test_un_retrait_mobile_money_est_initie_et_journalise(): void
    {
        Http::fake([
            '*/api/v1/payouts' => Http::response([
                'success' => true,
                'data' => [
                    'payout_id' => 'PO_123456',
                    'status' => 'processing',
                    'amount' => ['total' => 25000, 'currency' => 'XAF', 'fees' => 500, 'total_debited' => 25500],
                    'payout_method' => 'MTN_CMR',
                ],
            ]),
        ]);

        Sanctum::actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->postJson('/api/v1/admin/treasury/payouts', [
            'amount' => 25000,
            'channel_code' => 'MTN_CMR',
            'recipient_name' => 'Organisation ArtVibe',
            'recipient_phone' => '677112233',
        ])
            ->assertCreated()
            ->assertJsonPath('data.payout_id', 'PO_123456');

        Http::assertSent(function ($requete) {
            $corps = $requete->data();

            return str_ends_with($requete->url(), '/api/v1/payouts')
                && $corps['amount'] === 25000
                && $corps['channel_code'] === 'MTN_CMR'
                && $corps['recipient_phone'] === '+237677112233'
                && $corps['recipient_name'] === 'Organisation ArtVibe';
        });

        $this->assertTrue(
            ActivityLog::where('action', 'treasury.payout_created')->exists()
        );
    }

    public function test_un_retrait_mobile_money_au_dessus_du_plafond_est_refuse(): void
    {
        Http::fake();

        Sanctum::actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->postJson('/api/v1/admin/treasury/payouts', [
            'amount' => 600000,
            'channel_code' => 'MTN_CMR',
            'recipient_name' => 'Organisation ArtVibe',
            'recipient_phone' => '677112233',
        ])->assertStatus(422);

        Http::assertNothingSent();
    }
}
