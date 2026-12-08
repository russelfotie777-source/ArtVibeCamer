# Journal de bord

Etat d'avancement du projet, point d'arret et suite a donner.
**A lire avant toute reprise du code, et a mettre a jour a chaque fin de
session.** C'est ce fichier qui permet a quelqu'un d'autre de reprendre sans
avoir a reconstituer le contexte.

- **Echeance MVP** : 10 octobre 2026
- **Derniere mise a jour** : 8 decembre 2026

---

## Ou on en est

> **Ouvert au public le 11 octobre.** Premier encaissement reel abouti sur les
> deux operateurs. Procedure et pieges dans [DEPLOIEMENT.md](DEPLOIEMENT.md).
>
> | Couche | Adresse | Hebergeur |
> | --- | --- | --- |
> | Site et back-office | `https://artvibecamer.com` | Cloudflare Workers |
> | API | `https://api.artvibecamer.com` | Hostinger, PHP 8.4 |
>
> DNS gere par Cloudflare, enregistrement `api` en nuage gris pour que Laravel
> voie l'adresse reelle du visiteur. HTTPS, HSTS et en-tetes de securite poses
> sur les deux tiers. Cron de reconciliation actif.
>
> **Encaissement valide en production**, sur de vrais debits de 100 FCFA :
>
> | Operateur | Resultat | Frais |
> | --- | --- | --- |
> | MTN Mobile Money | `payment.completed` | 2 FCFA sur 100 |
> | Orange Money | `payment.completed` | 2 FCFA sur 100 |
>
> Notifications recues sur le webhook de production, **signature verifiee** dans
> les deux cas. La commission est donc bien de **2 %, identique sur les deux
> reseaux** — la question etait ouverte depuis le 7 octobre.

## Etat fonctionnel au 11 octobre

| Module | Backend | Interface |
| --- | --- | --- |
| Inscription individuelle et en groupe | Fait | Fait |
| Paiement, suivi et relance | Fait | Fait |
| Liste et fiche publiques des candidats | Fait | Fait |
| Achat de voix | Fait | Fait |
| Resultats publics | Fait | Fait |
| Tableau de bord, candidats, paiements et exports | Fait | Fait |
| Billetterie et QR codes | Fait | Fait |
| Controle des billets a l'entree | Fait | Fait |
| Categories, tarifs, reglages et moderation des votes | Fait | Fait |

Le parcours public en production couvre donc l'inscription et les fiches des
candidats ; l'interface d'achat de voix est livree et son ouverture reste
pilotee par les reglages de l'evenement. La billetterie, le scan et les ecrans
de configuration restent les prochains chantiers d'interface ; leurs services
et routes API existent deja.

## Ce qui est fait, en detail

### Base de donnees

19 migrations, verifiees sur MariaDB 10.4. Schema documente table par table
dans [DATABASE.md](DATABASE.md).

Seeders : 4 categories de concours (Danse, Chant, Comedie, Miss & Master),
3 categories de billets (Standard, VIP, VVIP), 19 reglages d'evenement et
1 compte super administrateur.

### API

Les routes sont exposees sous `/api/v1`; leur contrat est dans
[API.md](API.md).

Couche metier organisee en services :

| Fichier | Role |
| --- | --- |
| `Services/Payments/PaymentProcessor.php` | **Coeur du systeme.** Seul chemin de changement d'etat d'un paiement. Idempotent, atomique, verrouille |
| `Services/Payments/Fulfilment/*.php` | Delivrance des contreparties : numero de candidat, voix, billets |
| `Services/Payments/Drivers/*.php` | `fake` (hors ligne) et `elgiopay` (reel), derriere l'interface `PaymentGateway` |
| `Services/Registration/RegistrationService.php` | Creation du dossier + encaissement des frais |
| `Services/Voting/VoteService.php` | Achat et annulation de lots de voix |
| `Services/Ticketing/TicketingService.php` | Commande, reservation de jauge |
| `Services/Ticketing/TicketScanner.php` | Controle a l'entree |
| `Services/Reporting/StatsService.php` | Agregats du tableau de bord |

### Tests

```bash
cd backend && php artisan test
```

Repere historique du 10 octobre : **64 tests, 263 assertions**. La suite a
ensuite ete completee avec les cas observes en production, notamment le motif
d'echec renvoye au payeur.

Ils couvrent volontairement les invariants d'argent plutot que du CRUD :

- une inscription payee recoit un numero, un paiement refuse n'en recoit pas ;
- les numeros de candidat sont sequentiels par categorie ;
- les voix ne sont creditees qu'apres paiement ;
- le montant est calcule par le serveur, un prix envoye par le client est
  ignore ;
- **rejouer 4 fois une notification de paiement ne recompte pas les voix** ;
- un meme `event_id` n'est enregistre qu'une fois ;
- l'annulation d'un lot retire les voix du compteur ;
- un billet ne peut etre scanne qu'une fois ;
- la jauge ne peut pas etre depassee, le tarif est fige a la commande ;
- un agent de scan n'accede a rien d'autre que le scan ;
- les donnees personnelles des candidats ne sortent pas vers le public.

### Verifie manuellement avant la mise en ligne

Le parcours historique suivant a ete deroule contre le serveur local avant le
passage aux quatre categories et aux tarifs actuels : inscription Musique
(15 000 FCFA) → numero `AVC-MUS-001` attribue → validation back-office →
achat de 25 voix (2 500 FCFA) → commande de 3 billets (35 000 FCFA) →
3 billets emis avec QR → scan accepte puis refuse au second passage →
tableau de bord affichant 50 000 FCFA de recettes.

---

## Interface : refonte du 9 novembre

Le front a ete repris de bout en bout sur un systeme de jetons unique. Aucun
changement d'API, de route ni de comportement metier : seules les couches de
presentation et les libelles bougent.

### Ce qui change

- **Couleurs relevees sur le logo**, a la mediane des pixels de
  `public/marque/` : lettrage `#013c20`, etoile `#e29111`, jaune `#fabc0c`,
  rouge `#c70e20`, vert `#11953f`. Les neutres sont derives de la teinte du
  lettrage (oklch, teinte 156). Plus aucun gris-bleu : l'ancien fond
  `#e2e8ef` du back-office est remplace par un blanc pur et un fond de coque
  `#f7fbf8`. Chaque paire texte/fond est verifiee a 4,5:1 au moins, les
  contours de champ a 3:1.
- **Deux terrains, un seul jeu de roles.** `terrain-sombre` (le vert de la
  marque, grain a 6 %) et `terrain-clair` (blanc). Les composants ecrivent
  `bg-surface text-texte border-bordure` et prennent les valeurs du terrain qui
  les entoure. Le terrain clair passe au sombre avec
  `prefers-color-scheme: dark`. Consequence directe : le formulaire de vote,
  qui affichait ses etiquettes en vert sur vert, est lisible, et le hack
  `[&_label]:text-paper` du suivi de paiement a disparu.
- **Une seule famille**, Bricolage Grotesque, avec son axe de taille optique.
  Instrument Sans est retiree. Deux graisses, 400 et 600 ; seul le titre
  d'accueil monte a 700. Echelle fermee 12 · 14 · 16 · 18 puis fluide
  jusqu'a 96 px.
- **Rayons selon l'imbrication** (`rounded-controle` 8, `rounded-enfant` 4,
  `rounded-region` 12), trois ombres seulement, anneau de focus a deux
  couleurs sur tous les elements.
- **Accueil** : tableau des disciplines avec leurs tarifs reels (il avait
  disparu de la page), date de cloture et jours restants calcules depuis
  `registration_closes_at` a l'heure de Douala, piste d'inscription en trois
  etapes. Seule animation d'arrivee du site : le slogan qui se pose mot par
  mot (40 ms d'ecart, tout est en place avant 1,1 s). Desactivee avec
  `prefers-reduced-motion`.
- **Back-office** : coque a barre laterale, regions bordees, etats de chargement
  avec indicateur sur tous les boutons d'envoi.
- **Libelles** : verbe et objet sur les boutons (« Appliquer les filtres »,
  « Rejeter le dossier »), titres sans point final, apostrophes et espaces
  insecables francais. Le suivi d'un paiement de **vote** n'annonce plus une
  inscription et ne propose plus la relance, qui n'existe que pour les
  inscriptions.

### Verifie

`tsc`, `eslint` et `next build` passent. Captures en 1 440 px, 390 px et en
sombre sur toutes les pages publiques et le back-office, contre une base
locale peuplee par le parcours de `docs/TESTER.md` (driver `fake`). Navigation
au clavier controlee sur l'accueil et l'inscription.

### Reste a faire sur l'interface

- Relire l'accueil et les fiches avec de **vraies photos de candidats** : la
  production n'avait encore aucun profil valide au 9 novembre.
- Deployer, puis controler le rendu sur un telephone Android d'entree de
  gamme (le grain est une image SVG en fond, a surveiller sur ces appareils).
- L'ecran de vote est restyle mais appelle une route retiree de `main` le
  2 novembre (voir « Backend des votes » plus bas) : il refonctionnera quand
  ce backend sera reconstruit. Les captures ont ete faites sur l'etat
  anterieur, qui avait encore la route.

---

## Point d'arret actuel

### Pages disponibles

| Page | Chemin |
| --- | --- |
| Accueil, disciplines et tarifs | `/` |
| Formulaire d'inscription | `/inscription` |
| Suivi du paiement, relance en cas d'echec | `/paiement/[reference]` |
| Liste publique des candidats | `/candidats` |
| Fiche publique d'un candidat | `/candidats/[slug]` |
| Achat de voix | `/candidats/[slug]/voter` |
| Connexion de l'equipe | `/connexion` |
| Tableau de bord | `/admin` |
| Liste des candidats, filtres, recherche | `/admin/candidats` |
| Fiche candidat, validation et rejet | `/admin/candidats/[id]` |
| Suivi des paiements, verification | `/admin/paiements` |

### Suite a donner

1. Construire la billetterie publique et la page de recuperation des billets.
2. Construire l'ecran mobile de scan pour les agents d'entree.
3. Ajouter la page publique des resultats avec les cas `403` et
   `votes_count: null` prevus par l'API.
4. Completer le back-office : categories et tarifs, types de billets,
   annulation des votes suspects et reglages de l'evenement.
5. Executer `php artisan counters:recalculate --dry-run` avant toute
   proclamation de resultats.

### Ameliorations utiles apres le MVP

- Envoi du billet par email et WhatsApp (`ticket_orders.delivered_at` et
  `delivery_channel` sont deja prevus en base, rien n'est branche).
- Generation d'un PDF de billet.
- Notification du candidat a la validation de son dossier.
- Compte candidat permettant de suivre ses propres voix.
- Pagination par curseur sur `/admin/votes` si le volume devient important.

## Jalons historiques

- **7–8 octobre** : les scenarios d'echec et de delai du bac a sable Elgiopay
  sont corriges apres signalement ; le format divergent de `GET /balance`
  reste pris en charge par le driver.
- **10 octobre** : passage au couple `sk_...` / `pk_...`, validation locale du
  secret `whsec_...` et de trois cas de signature. L'URL de webhook n'etait
  alors pas encore declaree, faute de domaine stable.
- **11 octobre** : premier deploiement, branchement du domaine definitif,
  activation du cron et du webhook, puis ouverture au public. Les paiements
  reels MTN et Orange confirment la signature et la commission de 2 %.

---

## Pieges connus

Les points suivants ont deja coute du temps. Les lire evite de les
redecouvrir.

### MariaDB sous XAMPP

Le `mysql` du PATH pointe sur `/run/mysqld/mysqld.sock`, qui n'existe pas
quand la base est servie par XAMPP. Resultat : « Can't connect to local
server through socket », meme avec `DB_HOST=127.0.0.1`.

```bash
# Client
/opt/lampp/bin/mysql -u root --socket=/opt/lampp/var/mysql/mysql.sock
# .env
DB_SOCKET=/opt/lampp/var/mysql/mysql.sock
```

### Ne pas cacher d'objet avec le driver de cache `database`

Un objet serialise porte des octets NUL pour marquer ses proprietes
protegees. Ces octets ne survivent pas a un aller-retour dans la colonne texte
du cache : la valeur relue devient un `__PHP_Incomplete_Class` et tout casse.

`Setting::cached()` renvoie donc un **tableau associatif**, pas une
`Collection`. Ne pas revenir en arriere.

### Champs volontairement hors `$fillable`

`candidate_number` et `votes_count` ne sont pas mass-assignables : seuls le
fulfilment d'un paiement et les increments de vote y touchent. Si un
`MassAssignmentException` apparait sur ces champs, **ce n'est pas un bug du
modele** — c'est le garde-fou qui fonctionne. Utiliser `forceFill()` dans les
tests, et passer par le service metier dans le code applicatif.

### Les garde-fous Eloquent sont actifs hors production

`preventLazyLoading` et `preventSilentlyDiscardingAttributes` sont actives en
dev et en test. Une relation non chargee ou un attribut non fillable leve une
exception. C'est voulu : ces erreurs-la, en production, donnent des requetes
N+1 ou des ecritures partielles silencieuses sur des montants.

### Jetons Tailwind lies au terrain : `@theme inline`

Les couleurs de role (`--color-fond: var(--fond)`) sont declarees dans
`@theme inline`. Sans `inline`, Tailwind pose la valeur sur `:root`, ou
`var(--fond)` est resolu une fois pour toutes : un bloc `terrain-sombre` pose
dans une page claire garderait alors les couleurs claires.

La palette par defaut de Tailwind est retiree (`--color-*: initial`), comme
les graisses et les rayons. Une classe `text-gray-500` ou `font-medium`
compile donc vers **rien**, sans erreur. C'est voulu : une couleur hors des
roles ne doit pas passer. Si un element perd sa couleur, verifier d'abord
que la classe existe dans `globals.css`.

### Une variable absente annule toute la declaration

`animation: avc-monter 600ms var(--courbe) both` devient `animation: none`
si `--courbe` n'est pas definie, sans aucun message. Toute `var(--x)` des
feuilles de style doit avoir sa definition dans `globals.css`.

### Cache Turbopack et manque de memoire

Si la machine manque de memoire pendant `npm run dev`, Turbopack journalise
« Persisting failed … Cannot allocate memory » et peut ensuite servir une
**ancienne version compilee** de `globals.css`, meme apres redemarrage. Le
symptome : la page affiche l'ancien style alors que le fichier est a jour.
Arreter le serveur et supprimer `frontend/.next/dev/cache/turbopack`.

### Pas de `light-dark()` pour l'instant

Les valeurs sombres du terrain clair sont dupliquees dans une media query
plutot que d'utiliser `light-dark()`. La fonction n'existe que depuis
Chrome 123 : sur un navigateur integre plus ancien, encore courant sur les
telephones du public, toutes les couleurs tomberaient.

### Total des voix

Le total des voix d'un candidat est
`SUM(quantity) WHERE status = 'confirmed'`, **pas** `COUNT(*)` : une ligne de
`votes` represente un lot de plusieurs voix. Erreur facile a faire en
ajoutant une statistique.

### Binding des routes

Les modeles exposes au public se resolvent par `slug` ou `reference`. Le
back-office travaille sur des identifiants numeriques, d'ou les
`{candidate:id}` explicites dans la partie admin de `routes/api.php`. Oublier
le `:id` donne un 404 silencieux.

### Installation des dependances du front

Sur une connexion instable, `npm install` abandonne en cours de route et
laisse des fichiers **tronques** dans `node_modules`. Cela se manifeste plus
tard par des erreurs incomprehensibles : une erreur de syntaxe dans
`csstype`, ou un « Bus error » au build quand c'est un binaire natif
(`@next/swc-linux-x64-gnu`) qui est atteint.

Un `.npmrc` est versionne avec des delais etendus et `maxsockets=3`. En cas de
doute sur l'integrite d'une dependance native :

```bash
node -e "require('@next/swc-linux-x64-gnu')"   # plante = binaire corrompu
```

### next/headers ne franchit pas la frontiere client

`src/lib/api.ts` importe `next/headers` et porte `import "server-only"` : il
ne peut etre importe que depuis un composant serveur. L'URL publique de l'API
vit donc dans `src/lib/config.ts`, que les composants client utilisent.
Importer `api.ts` depuis un composant client casse le build.

### Next.js est fige a 16.3.8, et ce n'est pas un oubli

Le front tourne sur Cloudflare Workers via l'adaptateur OpenNext. **Next.js
16.4 le casse** : cette version deplace les preview props dans
`.next/server/preview-props.json`, un fichier que le chargeur de manifestes
de l'adaptateur ne reconnait pas. Toutes les routes dynamiques repondent
alors 500, avec l'erreur Cloudflare 1101 :

```
Error: Unexpected loadManifest(/.next/server/preview-props.json) call!
```

Constate en production le 11 octobre, sur next 16.4.0 et
@opennextjs/cloudflare 1.20.10. Le correctif est ouvert chez eux (PR #1356 et
#1428) mais pas publie.

La version est donc **figee sans accent circonflexe** dans `package.json` :
`"next": "16.3.8"`. Un `^` suffirait a ramener 16.4 au prochain `npm install`
et a remettre le site hors ligne.

**Le piege** : rien ne se voit en local. `next build` aboutit, `next start`
sert les pages normalement. L'erreur n'existe que dans le runtime Workers.
Toute montee de version de Next doit donc etre verifiee par un deploiement
reel, pas par un build.

A rouvrir des qu'une version de l'adaptateur integre ces correctifs.

### `env()` hors des fichiers de configuration

`TRUSTED_PROXIES` etait lu par `env()` dans `bootstrap/app.php`. Les
middlewares y sont configures **avant le chargement de la configuration**, et
des que `config:cache` est actif — donc en production — Laravel ne lit plus
le fichier `.env` du tout. Verifie : sous `config:cache`,
`env('TRUSTED_PROXIES')` renvoie `NULL` la ou le `.env` contient bien une
valeur.

Le garde-fou disparaissait donc silencieusement, precisement la ou il sert :
Laravel aurait vu l'adresse du serveur Next pour tous les visiteurs, et les
plafonds par IP auraient bloque le public des les premieres inscriptions.
Rien ne l'aurait signale, ni au deploiement ni dans les journaux.

Le reglage vit maintenant dans `config/trustedproxy.php`, que le middleware
`TrustProxies` lit au moment de la requete — c'est le chemin prevu par le
framework.

**Regle generale** : `env()` ne s'appelle que depuis `config/`. Partout
ailleurs, passer par `config()`. Un `grep -rn "env(" app/ routes/ bootstrap/`
doit rester vide.

### Limites de debit et rendu serveur

Les pages publiques sont rendues cote serveur, mais les ecritures sensibles
(inscription, vote, relance et suivi du paiement) partent directement du
navigateur vers l'API. L'enregistrement DNS `api` reste en nuage gris :
Laravel voit ainsi l'adresse du visiteur sans faire confiance a un proxy.

`TRUSTED_PROXIES` reste vide tant qu'aucun proxy precis n'est insere devant
l'API. Si l'architecture change, n'y inscrire que ses adresses verifiees et
jamais `*` : un client pourrait sinon choisir son adresse apparente et
contourner les limites de debit.

### Quatre categories, deux tarifs

Danse, Chant et Comedie se presentent en individuel (8 000 FCFA) ou en groupe
(10 000 FCFA). Miss & Master est individuel uniquement, a 10 000 FCFA : son
`group_fee` reste a `NULL`, ce qui ferme la formule groupe partout, du
formulaire jusqu'au service.

Le tarif n'est jamais lu dans la requete : `Category::feeFor()` le calcule a
partir de la categorie et de la formule. Un montant envoye par le navigateur
est ignore, et un test le verifie.

### Deux facons de tester un paiement

**Hors ligne**, avec `PAYMENT_DRIVER=fake` : tout numero **finissant par 0**
declenche un refus, les autres aboutissent immediatement. Pratique sans
connexion ; a savoir pour ne pas croire a un bug quand un test echoue avec un
numero en `...0`.

**Contre le bac a sable Elgiopay**, avec `PAYMENT_DRIVER=elgiopay`, le couple
`sk_test_…` / `pk_test_…`,
`ELGIOPAY_BASE_URL=https://sandbox-api.elgiopay.com` et
`ELGIOPAY_AUTH_KEY=publique`. Le resultat depend du numero du payeur :

| Numero Orange / MTN | Resultat |
| --- | --- |
| `699000000` / `677000000` | Paye immediatement |
| `699000010` / `677000010` | Paye apres 10 secondes |
| `699000030` / `677000030` | Paye apres 30 secondes |
| `699000060` / `677000060` | Paye apres 1 minute |
| `699000120` / `677000120` | Paye apres 2 minutes |
| `699000201` / `677000201` | Refus du payeur sur son telephone |
| `699000202` / `677000202` | Solde insuffisant |
| `699000203` / `677000203` | Pas valide a temps |
| `699000204` / `677000204` | Echec generique |

Tout autre numero aboutit immediatement.

Une commande deroule toute cette table d'un coup :

```bash
php artisan elgiopay:diagnostic                      # toute la batterie
php artisan elgiopay:diagnostic --rapide             # sans les confirmations differees
php artisan elgiopay:diagnostic --scenario=677000202 # un seul numero
```

**Cout mesure : 17 appels sur 73 secondes**, soit environ une requete toutes
les quatre secondes. La commande annonce son total a la fin — de quoi
repondre precisement si le fournisseur signale une charge excessive.

Utilisez `--scenario=` pour verifier un point precis. Rejouer toute la
batterie pour un seul cas multiplie la charge par huit sans rien apprendre de
plus.

Elle verifie d'abord la cle par une lecture du solde. Sans ce controle, une
cle refusee ferait echouer tous les appels et les scenarios qui attendent un
echec s'afficheraient « OK » — une integration donnee pour bonne alors
qu'elle ne s'authentifie meme pas.

Rien n'est ecrit en base : les transactions sont construites en memoire, pour
ne pas gonfler les recettes du tableau de bord avec des essais.

Depuis le 8 octobre, **tous ces numeros se comportent comme annonce**,
confirmations differees comprises.

**Les numeros a delai sont les plus utiles** : ils renvoient d'abord
`pending`, ce qui permet de verifier pour de vrai l'ecran d'attente du
candidat, l'interrogation du statut, et l'arrivee de la notification.

### Ecarts Elgiopay : signales le 7 octobre, corriges le 8

Trois ecarts avaient ete releves sur `sandbox-api.elgiopay.com` avec une cle
`pk_test_`. Signales a Elgiopay, **les deux premiers ont ete corriges le
lendemain** et verifies numero par numero.

| Point | Constate le 7 octobre | Etat |
| --- | --- | --- |
| Numeros d'echec `…201` a `…204` | Aboutissaient tous en `completed` | **Corrige.** Renvoient `failed` avec leur code |
| Numeros a delai `…010`, `…060` | Aboutissaient en une seconde | **Corrige.** 14 s et 1 min 4 s mesures |
| `GET /balance` | Champs au premier niveau, nommes `reserved_balance` et `balance`, valeurs en chaines decimales | Toujours different de la documentation |

`ElgiopayGateway::balance()` lit les deux formes et fonctionne : le solde
s'affiche correctement dans le diagnostic.

**Consequence pour le diagnostic** : les huit scenarios sont bloquants. Chacun
verifie un comportement reellement simule, et un ecart signale desormais une
regression — chez eux ou chez nous — et non une lacune connue.

**A retenir pour la suite** : un fournisseur corrige quand on lui envoie un
rapport precis, avec le numero concerne, la reponse obtenue et l'identifiant
de transaction. Le ton n'y est pour rien, la precision si.

### Orange n'etait verifie nulle part

Constate le 10 octobre en relisant la couverture : **tous les tests de la
passerelle passaient par un numero MTN.** Les numeros Orange n'apparaissaient
que dans les tests du driver de simulation, qui ne choisit aucun reseau.

La detection d'operateur elle-meme (`PaymentMethod::fromCameroonPhone`)
n'avait aucun test, alors que c'est elle qui decide du reseau de chaque
collecte. Une borne fausse, ou un `orange_money` mal orthographie, aurait
envoye **tous les payeurs Orange sur le reseau MTN** — un echec cote
operateur, apres notre reponse au candidat, donc invisible en developpement.

Trois tests comblent le trou :

| Test | Ce qu'il tient |
| --- | --- |
| `PaymentMethodTest` | Les deux plages et leurs frontieres : 654/655 et 684/685, le format international, les numeros hors plage |
| `test_un_numero_orange_part_sur_le_reseau_orange` | L'aller : un 699 produit bien `payment_method: orange_money` |
| `test_une_notification_orange_enregistre_le_bon_operateur` | Le retour : la notification Orange enregistre `OrangeMoney` sur la transaction |

Verifies par mutation : en remplacant `orange_money` par `mtn_mobile_money`
dans la correspondance, le test de l'aller echoue. Il tient donc vraiment la
regle, il ne se contente pas de passer.

**A retenir** : une couverture qui n'exerce qu'un operateur donne la meme
barre verte qu'une couverture complete. Ici la moitie des payeurs attendus
n'etait pas testee.

### Rattrapage en l'absence de webhook

Avant le branchement du domaine, aucune URL stable ne pouvait etre declaree
chez Elgiopay. Trois chemins permettaient tout de meme de confirmer un
paiement :

| Chemin | Quand | Delai de confirmation |
| --- | --- | --- |
| Ecran d'attente du candidat | Tant que l'onglet reste ouvert | 25 a 40 secondes |
| `payments:reconcile` | Toutes les 5 minutes, par le planificateur | 5 minutes au pire |
| Bouton « Verifier » du back-office | A la demande | Immediat |

`payments:reconcile` redemande d'abord l'etat reel a la passerelle et
n'expire que ce qu'elle ne reconnait toujours pas comme paye, dix minutes
apres le delai. Le cron doit donc tourner meme lorsque le webhook fonctionne :
il reste le filet de securite d'une notification perdue.

Depuis le 11 octobre, le webhook de production est actif a l'adresse exacte
`https://api.artvibecamer.com/api/v1/webhooks/payments/elgiopay`. Les
notifications signées constituent le chemin normal ; les trois mecanismes
ci-dessus restent des solutions de rattrapage. En local, lancer
`php artisan schedule:work` ou `php artisan payments:reconcile` a la main.

### Deux cles Elgiopay, une seule authentifie

Depuis le 10 octobre, le tableau de bord delivre un couple de cles par
application :

| Cle | Role annonce dans le tableau de bord |
| --- | --- |
| `sk_…` | Cle serveur secrete, a traiter comme un mot de passe |
| `pk_…` | Cle publique destinee aux parcours cote navigateur |

Le code conserve les deux dans `ELGIOPAY_SECRET_KEY` et
`ELGIOPAY_PUBLIC_KEY`; `ELGIOPAY_AUTH_KEY` choisit celle envoyee en jeton
Bearer. Les cles restent liees a leur environnement : une cle `test` est
refusee par l'hote live et reciproquement.

Les mesures ont contredit le role annonce par le tableau de bord :

| Date et environnement | Cle secrete | Cle publique |
| --- | --- | --- |
| 10 octobre, bac a sable | HTTP 401 | HTTP 200 |
| 11 octobre, production, application `ProductFinal` (`app_000016`) | HTTP 401 | HTTP 200 |

La cle live avait ete recopiee avec le bouton du tableau de bord et controlee
sans espace ni retour a la ligne. `ELGIOPAY_AUTH_KEY=publique` est donc le
reglage de production confirme, pas une hypothese ni un contournement limite
au bac a sable. L'ecart reste a signaler a Elgiopay, puisque leur interface
presente toujours la cle secrete comme credential serveur.

Deux tests tiennent explicitement les modes `secrete` et `publique`, afin
que la suite ne depende jamais du `.env` de la machine. Renouveler une cle
invalide immediatement la precedente : mettre le serveur a jour sans delai
apres une rotation.

### Commission et tresorerie

Observe sur une transaction reelle du bac a sable : **8 000 FCFA encaisses,
160 FCFA de frais, 7 840 FCFA nets — soit 2 %.** Confirme par le solde, qui
progresse de 7 840 XAF a chaque encaissement reussi.

**Confirme le 11 octobre en production** : 2 FCFA preleves sur 100, a
l'identique sur MTN et sur Orange. Reste a verifier si le taux s'applique
aussi au retrait.

L'argent ne part pas sur un compte Mobile Money : il s'accumule sur le solde
Elgiopay jusqu'a un retrait explicite (`POST /payouts` ou leur tableau de
bord).

La commission est desormais conservee sur chaque transaction (`fees`,
`net_amount`) et le tableau de bord distingue les trois chiffres : net recu,
encaisse brut, commission. Le net passe en premier, c'est celui qu'on
communique a l'organisateur et aux sponsors.

Les deux colonnes sont nullables : la simulation et les encaissements hors
ligne ne produisent pas de frais, et le net retombe alors sur le brut plutot
que de compter zero.

### Ne pas saturer la passerelle

Signale par Elgiopay : notre integration generait trop d'appels par seconde.

La cause n'etait pas le diagnostic mais **l'ecran d'attente du candidat** :
il interrogeait notre API toutes les 4 secondes, et chaque interrogation
repercutait un appel chez eux. A cent inscriptions simultanees, cela faisait
une vingtaine d'appels par seconde pour une information qui ne change
qu'une fois.

Trois reglages encadrent desormais la charge :

| Reglage | Defaut | Role |
| --- | --- | --- |
| `PAYMENT_VERIFICATION_INTERVAL` | 25 s | Intervalle minimal entre deux verifications d'une meme transaction |
| `ELGIOPAY_MAX_RPS` | 4 | Plafond d'appels sortants par seconde, tous processus confondus |
| Cadence du front | 4 s → 8 s → 15 s | S'allonge au fil de l'attente |

Si Elgiopay signale a nouveau une charge excessive, **baisser
`ELGIOPAY_MAX_RPS` avant tout le reste** : c'est le plafond dur, les deux
autres ne font que reduire le nombre d'appels candidats.

### Les notifications ne se configurent pas par requete

L'URL de webhook se declare **dans le tableau de bord Elgiopay**, pas dans
l'appel `POST /payments`. Si les paiements restent bloques en « en cours »
alors que l'argent est debite, c'est la premiere chose a verifier.

Pour tester en local, exposer le poste avec un tunnel (`ngrok`, `cloudflared`)
et declarer l'URL publique obtenue.

---

### Le motif d'echec, tel qu'Elgiopay le formule reellement

La traduction des motifs reconnait la cause sur des mots-cles. Le premier jeu
s'appuyait sur « not enough » — tournure plausible, mais pas celle d'Elgiopay,
qui ecrit :

> The customer does **not have enough** funds to complete this payment.

L'anglais intercale « have », aucun mot-cle ne declenchait, et le payeur
recevait le message generique la ou il fallait lui dire de recharger son
compte. Les mots-cles couvrent desormais `enough fund`, `enough money` et
`enough balance`.

**A retenir** : caler ces listes sur une chaine relevee en production, jamais
sur une formulation supposee. Le test porte sur la phrase exacte renvoyee le
11 octobre.

### Le recu de paiement

Un paiement abouti donne un recu en PDF, telechargeable depuis l'ecran de
suivi : `GET /api/v1/payments/{reference}/recu`.

Trois choix qui meritent d'etre connus avant d'y toucher :

| Choix | Raison |
| --- | --- |
| Le document dit ne pas valoir facture | L'evenement n'etablit pas de TVA ; delivrer une « facture » exposerait l'organisation |
| Un paiement non abouti renvoie 404 | Un recu est une preuve d'encaissement : en delivrer un sur un paiement echoue fournirait une preuve a qui n'a rien paye |
| Sous-ensemble de police active | 879 Ko sans, 24 Ko avec. Les payeurs telechargent en data mobile |

L'acces se fait sans authentification, comme l'ecran de suivi : c'est la
reference, aleatoire et connue du seul payeur, qui autorise la lecture.

### Les inscriptions se ferment toutes seules a leur date de fin

Constate le 31 octobre : `/inscription` annoncait « les inscriptions sont
fermees » alors que personne n'avait rien touche. Les quatre categories
portent `registration_closes_at`, posee par `CategorySeeder` — au 30 octobre
23:59:59 a l'origine. Passee cette date, `Category::isRegistrationOpen()`
renvoie faux : ce n'est pas une panne, c'est le comportement prevu, mais
aucun ecran ne le signale.

**Pour rouvrir ou prolonger**, modifier la date sur le serveur, et non le
reglage `registration_enabled`, qui restait ouvert pendant tout l'incident :

```bash
/opt/alt/php84/usr/bin/php artisan tinker --execute="
foreach (App\Models\Category::all() as \$c) {
    \$c->registration_closes_at = Illuminate\Support\Carbon::parse('2026-11-30 23:59:59', 'Africa/Douala')->utc();
    \$c->save();
}"
```

Trois points a ne pas rater :

- **`->utc()` est necessaire.** Eloquent ecrit l'heure de l'instance sans la
  convertir, et le fuseau applicatif est UTC. Sans lui, « 23:59:59 Douala »
  etait stocke tel quel puis relu en UTC : la cloture tombait une heure trop
  tard.
- **Le texte affiche est un reglage a part** : `registration_window`
  (« Du 10 octobre au 30 novembre 2026 »). Le changer seul ne rouvre rien ;
  changer la date seule laisse une phrase fausse sur le site.
- **Le seeder doit suivre.** Sinon un `db:seed` remettrait l'ancienne date.

Date actuelle : **30 novembre 2026**. Les castings sont annonces les 8 et
16 novembre : ils tombent donc avant la cloture, a reconcilier avec
l'organisation si les dossiers doivent etre valides avant.

### Backend des votes : reconstruit et valide (15 novembre 2026)

La logique metier des votes a ete reconstruite conformement a
[EXERCICE-VOTE.md](EXERCICE-VOTE.md) :
- `StoreVoteRequest` avec normalisation du telephone camerounais et validation de quantite ;
- `VoteService` avec calcul serveur du montant unitaire, atomicite SQL, empreinte anti-fraude et annulation sous verrou ;
- `VoteFulfilment` idempotent implementant `Fulfilment` (credit des voix au candidat et a la categorie a la confirmation du paiement, retrait a l'invalidation) ;
- Raccordement dans `PaymentProcessor::fulfilmentFor(TransactionType::Vote)` ;
- Controleurs `Site\VoteController` et `Admin\VoteController` (liste filtree, detection `suspicious`, `cancel`) ;
- Ressource `VoteResource` avec masquage des champs sensibles hors back-office ;
- Restauration des quatre routes publiques et d'administration dans `routes/api.php`.

**Critere atteint** : 70 tests sur 70 passent au vert (282 assertions). Code formate sous Pint (PSR-12).

### Parcours vote et classements frontend (15 novembre 2026)

Mise en place et validation du parcours complet de vote et de la page de resultats conformement a la Phase 2 :
- **Ecran d'achat de voix** : verification du raccordement de `/candidats/[slug]/voter` avec `FormulaireVote.tsx`, gestion des paliers de voix, validation des coordonnees et redirection fluide vers le suivi de paiement.
- **Suivi de paiement de vote** : enrichissement de `PaymentController::candidat` pour retourner les metadonnees du candidat et la quantite de voix attribuees (`vote_quantity`). Adaptation de `SuiviPaiement.tsx` pour afficher le candidat soutenu et les voix creditees en lieu et place du formulaire d'inscription.
- **Page publique de resultats (`/resultats`)** : consommation de `GET /api/v1/results`, ecran d'attente soigné en cas de 403 / `results_public: false`, masquage du decompte exact si `show_vote_counts: false`, podium avec estrades stylisees pour les 3 premiers et tableau des rangs suivants par categorie.
- **Navigation** : ajout du lien direct vers `/resultats` dans `NavSite.tsx`.
- **Qualite et tests** : 71 tests PHPUnit valides (287 assertions), verification TypeScript sans erreur (`npx tsc --noEmit`), ESLint et Pint au vert.

### Billetterie publique et retrait des billets (16 novembre 2026)

Mise en place et validation du module de billetterie publique et d'emission des e-billets conformement a la Phase 3 :
- **Page billetterie (`/billetterie`)** : consommation de `GET /api/v1/ticket-types` (Standard, VIP, VVIP), selecteur de quantites par pas avec verification des jauges et plafonds par commande, formulaire acheteur (nom, telephone Mobile Money, email facultatif), soumission securisee vers `POST /api/v1/ticket-orders` et redirection vers `/paiement/[reference]`.
- **Suivi de paiement de billetterie** : enrichissement de `PaymentController::show` et `recu()` pour supporter `TransactionType::Ticket` avec retour de `ticket_order` dans les metadonnees, affichage du recapitulatif des places et bouton d'acces immediat aux billets des confirmation.
- **Page de retrait des e-billets (`/billets/[reference]`)** : consommation de `GET /api/v1/ticket-orders/{reference}`, generation dynamique et autonome de QR codes nets via les jetons `qr_token` de chaque billet individuel, affichage du code de secours dictable court (`AVC-T-XXXXXX`) en cas d'ecran illisible, vue optimisee pour l'impression papier et les scans d'entree nocturnes (`@media print` avec bouton `BoutonImprimer`).
- **Navigation** : ajout du lien vers `/billetterie` dans `NavSite.tsx`.
- **Qualite et tests** : 72 tests PHPUnit au vert (292 assertions), nouveau test de verification du suivi de paiement billetterie, validation TypeScript et ESLint a zero erreur.

### Interface mobile de controle a l'entree (scan) (17 novembre 2026)

Mise en place et validation de l'interface mobile de scan et de controle d'entree conformement a la Phase 4 :
- **Page de scan d'acces (`/admin/scan`)** : interface dediee aux agents de securite et equipes d'accueil (`capabilities.scan: true` pour super_admin, admin et scanner). Redirection automatique des comptes au profil purement scanner vers cette page.
- **Scanner camera en direct** : integration de `html5-qrcode` avec ciblage prioritaire de la camera dorsale (`facingMode: "environment"`), gestion des autorisations et extinction propre lors des demontages.
- **Saisie de secours dictable** : champ texte avec passage automatique en majuscules pour traiter les billets presentes sur des ecrans casses ou des impressions froissees via leur code court (`AVC-T-XXXXXX`).
- **Retour visuel immediat plein ecran** : verdict visuel a fort contraste recouvrant tout l'ecran pour une lisibilite immediate de nuit ou en plein soleil : vert eclatant en cas d'entree autorisee (`granted: true`), rouge vif en cas de refus (billet deja utilise, commande impayee, code inconnu ou contrefait) avec rappel du nom du porteur et du type de place. Fermeture tactile ou temporisee a 3,2 secondes.
- **Signaux audio et haptiques** : synthese directe de sons d'entree par l'API Web Audio (carillon aigu pour acces valide, double bip grave pour rejet) sans aucun chargement de fichier externe audio lourd, completee de vibrations haptiques sur smartphone (`navigator.vibrate`).
- **Compteurs et statistiques d'entree en temps reel** : consommation de `GET /api/v1/admin/scan/stats` avec jauge de progression (entrees scannees, billets restants a entrer, taux d'entree et alertes de rejets), selecteur de porte memorise localement (`localStorage`) et journal des scans recents.
- **Navigation d'administration** : mise a jour de `NavAdmin.tsx` et `app/admin/layout.tsx` pour adapter dynamiquement la navigation selon les habilitations (`capabilities.back_office` et `capabilities.scan`).
- **Qualite et tests** : 72 tests PHPUnit au vert (292 assertions), verification TypeScript (`npx tsc --noEmit`) et lint ESLint a zero erreur.

### Alignement typographique et disposition sur la production (17 novembre 2026)

Mise en conformite stricte du rendu local avec la version en production (`artvibecamer.com`) :
- **Autonomie typographique de Bricolage Grotesque** : integration directe des fichiers WOFF2 (`bricolage-latin.woff2`, `bricolage-latin-ext.woff2`, `bricolage-vietnamese.woff2`) dans `public/fonts/` et configuration double via `next/font/local` dans `layout.tsx` et `@font-face` dans `globals.css`. Cela elimine definitivement toute dependance vers Google Fonts en local et assure l'application de la chasse resserree (`"wdth" 85`).
- **Disposition exacte du titre Hero** : calage strict du titre principal sur 3 lignes majestueuses identiques a la production ("La culture, les talents / et l'art camerounais / sur une seule scene.").
- **Alignement du Hero et de la navigation** : conservation du bouton principal unique "Inscrire mon talent" sur la scene d'accueil et alignement des liens d'en-tete (`Candidats`, `S'inscrire`, `Organisation`) conformement a l'experience utilisateur en ligne.
- **Qualite** : TypeScript et ESLint a zero erreur.

### Completion du back-office (18 novembre 2026)

Mise en place et validation des interfaces de pilotage du back-office conformement a la Phase 5 :
- **Moderation des votes (`/admin/votes`)** : listing complet avec filtres par categorie, statut, telephone du votant et adresse IP. Onglet dedie aux « Lots suspects » (`/api/v1/admin/votes/suspicious`) avec seuil de declenchement configurable, table de concentration par IP et par empreinte de navigateur. Modal d'annulation securise avec saisie obligatoire du motif et retrait atomique des voix du candidat sous verrou.
- **Gestion des categories et tarifs (`/admin/categories`)** : fiches des disciplines avec vue synthetique des tarifs (individuel, groupe, prix unitaire de la voix), des echeances de cloture des inscriptions et des votes, et compteurs denormalises. Modal de modification avec verification des montants en entiers de FCFA et controle des autorisations (`capabilities.manage`).
- **Gestion des jauges de billetterie (`/admin/billetterie`)** : tableau de bord de billetterie affichant en temps reel les billets vendus, les places reservees en cours de confirmation, les places disponibles restantes et les recettes cumulees. Jauges visuelles de progression et formulaire d'ajustement empechant d'abaisser la jauge en-dessous des places deja engagees.
- **Reglages globaux de l'evenement (`/admin/reglages`)** : interrupteurs temps reel (inscriptions ouvertes, votes ouverts, billetterie active, affichage des resultats et decompte exact des voix, validation automatique des dossiers). Formulaire de modification des coordonnees officielles, lieux de castings et slogan principal.
- **Navigation** : enrichissement de `NavAdmin.tsx` pour integrer les nouvelles sections avec filtrage automatique selon les habilitations du compte connecte.
- **Qualite et tests** : 72 tests PHPUnit au vert (292 assertions), validation Pint PSR-12, TypeScript et ESLint a zero erreur.

### Resolution du listing des votes et enrichissement du menu public (18 novembre 2026)

Correctif d'affichage de la moderation des votes et amelioration de la navigation publique :
- **Eager loading complet du candidat** : correction dans `VoteController::index` du `with(['candidate'])` afin d'inclure l'attribut `registration_type` requis par `CandidateResource`, et securisation null-safe (`?->`) dans `CandidateResource`. L'API `GET /api/v1/admin/votes` repond desormais avec code 200 et la totalite des votes enregistres.
- **Enrichissement de la navigation publique** : reintegration dans `NavSite.tsx` des liens directs vers `Resultats` (`/resultats`) et `Billetterie` (`/billetterie`) aux cotes de `Candidats`, `S'inscrire` et `Organisation` pour une meilleure experience de navigation des visiteurs.
- **Qualite et tests** : 72 tests PHPUnit au vert, TypeScript et ESLint a zero erreur.

### Alignement Elgiopay OpenAPI 3.1.0, cartes bancaires et tresorerie (8 decembre 2026)

Alignement integral du driver Elgiopay sur la specification OpenAPI 3.1.0 officielle et activation des paiements par carte bancaire et des outils de tresorerie :
- **Codes canaux et format E.164** : envoi de `channel_code` (`MTN_CMR`, `ORANGE_CMR`) au lieu du champ historique `payment_method` sur `POST /api/v1/payments`, avec `customer_phone` au format `+237...`.
- **Reconnaissance des retours operateur** : `versPaymentStatus()` mappe a la fois les nouveaux codes canaux (`MTN_CMR`, `ORANGE_CMR`) et les libelles historiques (`mtn_mobile_money`, `orange_money`, `card`).
- **Authentification par defaut et plafond Mobile Money** : passage de `ELGIOPAY_AUTH_KEY` a `publique` (`pk_test_` / `pk_live_`) par defaut conformement a la spec, et garde-fou `MOBILE_MONEY_MAX_AMOUNT` a 500 000 FCFA sur les encaissements et retraits Mobile Money.
- **Cartes bancaires (Visa / Mastercard via Stripe Elements + 3D Secure)** : support de `POST /api/v1/card-payment/sessions` dans `ElgiopayGateway`, ouverture du choix `mobile_money` / `card` sur les inscriptions, votes (sans numero camerounais obligatoire pour la diaspora) et billetterie cote API et formulaires Next.js.
- **Tresorerie et retraits (`super_admin`)** : methodes `wallets()`, `validateRecipient()`, `listPayouts()`, `payoutStatus()` et `createPayout()` dans `ElgiopayGateway`, exposees via `Admin\TreasuryController` sous `/api/v1/admin/treasury/*` avec journalisation d'audit (`treasury.payout_created`) et restriction stricte `canAdministrate`.
- **Qualite et tests** : 78 tests PHPUnit au vert (318 assertions), Pint PSR-12 vert, TypeScript et ESLint a zero erreur.

## Decisions prises, et pourquoi

Le raisonnement complet est dans [ARCHITECTURE.md](ARCHITECTURE.md). En
resume :

| Decision | Raison courte |
| --- | --- |
| Montants en entiers de FCFA | Devise sans sous-unite, aucun `float` ne touche a un montant |
| Une seule table `transactions` | Recettes consolidees en un `GROUP BY`, reconciliation unique avec l'operateur |
| Rien n'est delivre avant paiement | Un billet en base est un billet paye, une voix comptee est une voix payee |
| Passerelles derriere une interface | Developper sans attendre les credentials, changer d'operateur sans toucher au metier |
| Compteurs de votes denormalises | Le classement est la page la plus consultee ; `counters:recalculate` fait foi en cas de doute |
| Scan par `UPDATE` conditionnel | Deux agents scannant le meme billet au meme instant : une seule entree autorisee |
| Reservation de jauge | Eviter d'encaisser deux acheteurs pour la meme derniere place |
| Aucun blocage automatique sur IP | Une connexion partagee peut masquer des centaines de votants legitimes ; bloquer reviendrait a refuser de l'argent reel |
| Pas de page de creation de compte | Le back-office donne acces aux recettes et aux donnees personnelles |
| Tests sur MySQL et non SQLite | Le schema s'appuie sur des comportements propres a MySQL/MariaDB (verrous, ENUM) |

---

## Comment reprendre

```bash
# Backend
cd backend
composer install
cp .env.example .env && php artisan key:generate
# renseigner DB_* (et DB_SOCKET sous XAMPP)
php artisan migrate --seed
php artisan storage:link
php artisan serve

# Verifier que tout va bien
php artisan test

# Frontend
cd ../frontend
npm install
npm run dev
```

Compte de travail en local : `admin@artvibecamer.cm` / `password`.
