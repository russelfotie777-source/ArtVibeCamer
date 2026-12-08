<?php

use App\Services\Payments\Drivers\ElgiopayGateway;
use App\Services\Payments\Drivers\FakeGateway;

return [

    /*
    |---------------------------------------------------------------------------
    | Passerelle active
    |---------------------------------------------------------------------------
    | `fake` encaisse sans appel reseau : c'est le driver de developpement et
    | de test, il permet de derouler tout le parcours sans credentials.
    | Il est refuse en production par PaymentManager.
    */

    'driver' => env('PAYMENT_DRIVER', 'fake'),

    'currency' => env('PAYMENT_CURRENCY', 'XAF'),

    /*
    | Delai laisse au payeur pour valider sur son telephone. Passe ce delai la
    | transaction est marquee `expired` et la jauge de tickets est liberee.
    */
    'payment_timeout_minutes' => (int) env('PAYMENT_TIMEOUT_MINUTES', 15),

    /*
    | Intervalle minimal entre deux verifications d'une meme transaction
    | aupres de la passerelle. L'ecran d'attente interroge notre API bien plus
    | souvent que cela ; seule une interrogation sur N atteint la passerelle.
    */
    'verification_interval_seconds' => (int) env('PAYMENT_VERIFICATION_INTERVAL', 25),

    /*
    | Bornes de montant, garde-fou contre une erreur de saisie ou une
    | manipulation du formulaire cote client.
    */
    'min_amount' => 100,
    'max_amount' => 5_000_000,

    'drivers' => [

        'fake' => [
            'class' => FakeGateway::class,
            // Simule un echec pour les numeros finissant par ce chiffre,
            // afin de pouvoir tester le parcours "paiement refuse".
            'failing_phone_suffix' => '0',
        ],

        /*
         * Elgiopay — collecte MTN MoMo et Orange Money.
         *
         * Le parcours est asynchrone : on declenche la collecte, l'operateur
         * envoie une demande de code au payeur, et Elgiopay notifie le
         * resultat sur notre webhook. La transaction reste donc `processing`
         * quelques dizaines de secondes.
         *
         * L'URL de notification se configure dans le tableau de bord
         * Elgiopay, et non par requete :
         *   https://<domaine>/api/v1/webhooks/payments/elgiopay
         */
        'elgiopay' => [
            'class' => ElgiopayGateway::class,

            // sandbox-api.elgiopay.com pour les tests, api.elgiopay.com en
            // production. L'API refuse tout autre sous-domaine, et une cle
            // n'authentifie que l'hote de son environnement : une cle
            // `..._test_...` est refusee sur api.elgiopay.com, et l'inverse.
            'base_url' => env('ELGIOPAY_BASE_URL', 'https://sandbox-api.elgiopay.com'),

            /*
             * Elgiopay delivre un couple de cles par application.
             *
             *   pk_test_... / pk_live_...  Cle publique utilisee en jeton Bearer
             *                              selon la specification OpenAPI 3.1.0.
             *   sk_test_... / sk_live_...  Cle secrete conservee si un endpoint
             *                              ou une revision future l'exige.
             *
             * `ELGIOPAY_API_KEY` reste lu en dernier recours pour garder la
             * compatibilite avec les anciens deploiements.
             */
            'secret_key' => env('ELGIOPAY_SECRET_KEY') ?: env('ELGIOPAY_API_KEY'),
            'public_key' => env('ELGIOPAY_PUBLIC_KEY') ?: env('ELGIOPAY_API_KEY'),

            /*
             * Laquelle des deux cles authentifie nos appels serveur :
             * `publique` (reglage officiel OpenAPI 3.1.0) ou `secrete`.
             */
            'auth_key' => env('ELGIOPAY_AUTH_KEY', 'publique'),

            // whsec_... Affiche une seule fois a la creation et a chaque
            // rotation : sans lui, aucune notification n'est acceptee.
            'webhook_secret' => env('ELGIOPAY_WEBHOOK_SECRET'),

            // Tolerance sur l'horodatage de signature, en secondes.
            // Au-dela, la notification est traitee comme un rejeu.
            'signature_tolerance' => (int) env('ELGIOPAY_SIGNATURE_TOLERANCE', 300),

            /*
             * Plafond Mobile Money documente par Elgiopay (MOBILE_MONEY_MAX_AMOUNT)
             * pour un encaissement ou un retrait unitaire. Les paiements par carte
             * bancaire restent bornes par `payments.max_amount`.
             */
            'mobile_money_max_amount' => (int) env('ELGIOPAY_MOBILE_MONEY_MAX_AMOUNT', 500_000),

            /*
             * Plafond d'appels sortants, toutes requetes confondues et tous
             * processus confondus. La passerelle est un service partage :
             * au-dela, on attend plutot que de la saturer.
             */
            'requetes_par_seconde' => (int) env('ELGIOPAY_MAX_RPS', 4),
        ],

    ],

    /*
    |---------------------------------------------------------------------------
    | Limitation du nombre de votes par achat
    |---------------------------------------------------------------------------
    */

    'votes' => [
        'min_quantity' => 1,
        'max_quantity' => (int) env('VOTE_MAX_QUANTITY', 1000),
    ],

];
