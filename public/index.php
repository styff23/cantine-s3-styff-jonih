<?php

declare(strict_types=1);


require __DIR__ . '/../vendor/autoload.php';

Flight::set('flight.views.path', __DIR__ . '/../views');

const CAPACITE_JOURNALIERE = 120;

function connexionDb(): PDO
{
    $dbPath = __DIR__ . '/../data/cantine.db';
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

function menuExiste(PDO $pdo, string $code): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM menus WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => trim($code)]);

    return $stmt->fetchColumn() !== false;
}

function obtenirPrixMenu(PDO $pdo, string $code): int
{
    $stmt = $pdo->prepare('SELECT prix FROM menus WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => trim($code)]);
    $prix = $stmt->fetchColumn();

    if ($prix === false) {
        throw new RuntimeException('Menu introuvable : ' . $code);
    }

    return (int) $prix;
}

function estDateIsoValide(string $date): bool
{
    $date = trim($date);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    [$annee, $mois, $jour] = array_map('intval', explode('-', $date));

    return checkdate($mois, $jour, $annee);
}

function compterJoursPeriode(string $dateDebut, string $dateFin): int
{
    $tz = new DateTimeZone('UTC');
    $debut = new DateTimeImmutable(trim($dateDebut) . ' 00:00:00', $tz);
    $fin = new DateTimeImmutable(trim($dateFin) . ' 00:00:00', $tz);

    return (int) $debut->diff($fin)->days + 1;
}

function validerR1(PDO $pdo, string $client, string $couvertsBrut, string $menu): ?string
{
    $clientTrim = trim($client);
    $longueur = function_exists('mb_strlen')
        ? mb_strlen($clientTrim, 'UTF-8')
        : strlen($clientTrim);

    if ($longueur < 1 || $longueur > 40) {
        return 'R1 : le nom du client doit contenir entre 1 et 40 caractères.';
    }

    $couvertsTrim = trim($couvertsBrut);
    if (!preg_match('/^\d+$/', $couvertsTrim)) {
        return 'R1 : le nombre de couverts doit être un entier entre 1 et 50.';
    }

    $couverts = (int) $couvertsTrim;
    if ($couverts < 1 || $couverts > 50) {
        return 'R1 : le nombre de couverts doit être compris entre 1 et 50.';
    }

    $menuTrim = trim($menu);
    if ($menuTrim === '' || !menuExiste($pdo, $menuTrim)) {
        return 'R1 : le menu sélectionné n\'existe pas.';
    }

    return null;
}

function validerR2(string $dateDebut, string $dateFin): ?string
{
    $debutTrim = trim($dateDebut);
    $finTrim = trim($dateFin);

    if (!estDateIsoValide($debutTrim)) {
        return 'R2 : la date de début est invalide (format attendu : AAAA-MM-JJ).';
    }

    if (!estDateIsoValide($finTrim)) {
        return 'R2 : la date de fin est invalide (format attendu : AAAA-MM-JJ).';
    }

    if ($finTrim < $debutTrim) {
        return 'R2 : la date de fin doit être supérieure ou égale à la date de début.';
    }

    $dureeJours = compterJoursPeriode($debutTrim, $finTrim);
    if ($dureeJours > 5) {
        return 'R2 : la durée de réservation ne peut pas dépasser 5 jours (demandé : ' . $dureeJours . ' jours).';
    }

    return null;
}

function validerR3(string $dateJour, string $dateDebut): ?string
{
    $jourTrim = trim($dateJour);
    $debutTrim = trim($dateDebut);

    if (!estDateIsoValide($jourTrim)) {
        return 'R3 : la date du jour est invalide (format attendu : AAAA-MM-JJ).';
    }

    $jour = new DateTimeImmutable($jourTrim . ' 00:00:00', new DateTimeZone('UTC'));
    $debut = new DateTimeImmutable($debutTrim . ' 00:00:00', new DateTimeZone('UTC'));

    $ecartJours = $debut < $jour
        ? -((int) $debut->diff($jour)->days)
        : (int) $jour->diff($debut)->days;

    if ($ecartJours < 2) {
        return 'R3 : le premier jour doit tomber au moins 2 jours après la date du jour (écart actuel : ' . $ecartJours . ' jour(s)).';
    }

    return null;
}

function validerR4(PDO $pdo, string $dateDebut, string $dateFin, int $couvertsDemandes): ?string
{
    $tz = new DateTimeZone('UTC');
    $courant = new DateTimeImmutable(trim($dateDebut) . ' 00:00:00', $tz);
    $fin = new DateTimeImmutable(trim($dateFin) . ' 00:00:00', $tz);

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(couverts), 0)
         FROM reservations
         WHERE statut = 'confirmee'
           AND date_debut <= :jour
           AND date_fin >= :jour"
    );

    while ($courant <= $fin) {
        $jourIso = $courant->format('Y-m-d');
        $stmt->execute([':jour' => $jourIso]);
        $dejaReserves = (int) $stmt->fetchColumn();
        $total = $dejaReserves + $couvertsDemandes;

        if ($total > CAPACITE_JOURNALIERE) {
            $restants = max(0, CAPACITE_JOURNALIERE - $dejaReserves);
            return sprintf(
                'R4 : capacité dépassée le %s (%d déjà réservés + %d demandés = %d > %d ; places restantes : %d).',
                $jourIso,
                $dejaReserves,
                $couvertsDemandes,
                $total,
                CAPACITE_JOURNALIERE,
                $restants
            );
        }

        $courant = $courant->modify('+1 day');
    }

    return null;
}

/** @param array<string, string> $saisie */
function rendreAccueil(
    PDO $pdo,
    ?string $message,
    string $type,
    array $saisie,
    string $dateJour
): void {
    $menus = $pdo
        ->query('SELECT code, libelle, prix FROM menus ORDER BY prix')
        ->fetchAll();

    $reservations = $pdo
        ->query('SELECT * FROM reservations ORDER BY date_debut, id')
        ->fetchAll();

    Flight::render('accueil', [
        'reservations' => $reservations,
        'menus' => $menus,
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => $dateJour,
    ]);
}

Flight::route('GET /', function (): void {
    $pdo = connexionDb();
    rendreAccueil($pdo, null, 'succes', [], '2026-03-02');
});

Flight::route('POST /reserver', function () {
    $pdo  = Database::connexion();
    $data = Flight::request()->data;

    $saisie = [
        'client'     => trim($data->client ?? ''),
        'menu'       => trim($data->menu ?? ''),
        'couverts'   => trim($data->couverts ?? ''),
        'date_debut' => trim($data->date_debut ?? ''),
        'date_fin'   => trim($data->date_fin ?? ''),
    ];
    $dateJour = trim($data->date_jour ?? '2026-03-02');

    // Prix du couvert (0 si le menu n'existe pas)
    $stmt = $pdo->prepare('SELECT prix FROM menus WHERE code = ?');
    $stmt->execute([$saisie['menu']]);
    $prix = (int) $stmt->fetchColumn();

    // ===== CONDITIONS =====
    if ($saisie['client'] === '' || $saisie['couverts'] === '' || $saisie['date_debut'] === '' || $saisie['date_fin'] === '') {
        $erreur = 'Tous les champs sont obligatoires.';
    } elseif ($prix === 0) {
        $erreur = 'Menu inconnu.';
    } elseif ((int) $saisie['couverts'] < 1) {
        $erreur = 'Le nombre de couverts doit être positif.';
    } elseif ($saisie['date_fin'] < $saisie['date_debut']) {
        $erreur = 'Le dernier jour est avant le premier jour.';
    }

    if (isset($erreur)) {
        $_SESSION['saisie'] = $saisie;
        Flight::redirect('/?erreur=' . urlencode($erreur));
        return;
    }

    // ===== CALCUL =====
    $jours = (new DateTime($saisie['date_debut']))->diff(new DateTime($saisie['date_fin']))->days + 1;
    $repas = (int) $saisie['couverts'] * $jours;
    $ecart = (new DateTime($dateJour))->diff(new DateTime($saisie['date_debut']))->days;

    $montant = $repas * $prix;                                         // R5 : base
    if ($ecart >= 2 && $ecart <= 4) $montant += intdiv($montant, 10);  // R5 : express +10 %
    if ($repas >= 100)              $montant -= intdiv($montant, 10);  // R6 : grand groupe -10 %
    $montant = (int) (ceil($montant / 100) * 100);                     // R7 : arrondi

    // ===== ENREGISTREMENT =====
$pdo->prepare('INSERT INTO reservations (client, menu, couverts, date_debut, date_fin, montant, date_reservation)
               VALUES (:client, :menu, :couverts, :date_debut, :date_fin, :montant, :date_reservation)')
    ->execute($saisie + ['montant' => $montant, 'date_reservation' => $dateJour]);

    Flight::redirect('/');
});

Flight::route('POST /annuler/@id', function ($id) {
    $pdo  = Database::connexion();
    $data = Flight::request()->data;

    $dateJour = trim($data->date_jour ?? '2026-03-02');

    // Lire la réservation
    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
    $stmt->execute([$id]);
    $r = $stmt->fetch();

    // ===== CONDITIONS =====
    if (!$r) {
        $erreur = 'Réservation inconnue.';
    } elseif ($r['statut'] === 'annulee') {
        $erreur = 'Réservation déjà annulée.';
    } else {
        // Écart = jours entre la date du jour et le premier jour (négatif si déjà commencée)
        $debut = new DateTime($r['date_debut']);
        $jour  = new DateTime($dateJour);
        $ecart = (int) $jour->diff($debut)->format('%r%a');

        if ($ecart < 0) {
            $erreur = 'Annulation refusée : la réservation a déjà commencé.';
        }
    }

    if (isset($erreur)) {
        Flight::redirect('/?erreur=' . urlencode($erreur));
        return;
    }

    // ===== POURCENTAGE DE REMBOURSEMENT =====
    if ($ecart >= 7) {
        $pourcentage = 100;
    } elseif ($ecart >= 3) {
        $pourcentage = 50;
    } else {
        $pourcentage = 0;
    }

    $remboursement = intdiv($r['montant'] * $pourcentage, 100);

    // ===== MISE À JOUR =====
    $pdo->prepare("UPDATE reservations
                   SET statut = 'annulee', date_annulation = ?, remboursement = ?
                   WHERE id = ?")
        ->execute([$dateJour, $remboursement, $id]);

    Flight::redirect('/?annule=1');
});
// Vos routes sont à ajouter ici, avant Flight::start() (voir ENONCE.md).

    $saisie = [
        'client' => (string) ($data->client ?? ''),
        'menu' => (string) ($data->menu ?? ''),
        'couverts' => (string) ($data->couverts ?? ''),
        'date_debut' => (string) ($data->date_debut ?? ''),
        'date_fin' => (string) ($data->date_fin ?? ''),
        'date_jour' => (string) ($data->date_jour ?? '2026-03-02'),
    ];

    $dateJour = trim($saisie['date_jour']) !== '' ? trim($saisie['date_jour']) : '2026-03-02';

    $erreurR1 = validerR1($pdo, $saisie['client'], $saisie['couverts'], $saisie['menu']);
    if ($erreurR1 !== null) {
        rendreAccueil($pdo, $erreurR1, 'erreur', $saisie, $dateJour);
        return;
    }

    $erreurR2 = validerR2($saisie['date_debut'], $saisie['date_fin']);
    if ($erreurR2 !== null) {
        rendreAccueil($pdo, $erreurR2, 'erreur', $saisie, $dateJour);
        return;
    }

    $erreurR3 = validerR3($dateJour, $saisie['date_debut']);
    if ($erreurR3 !== null) {
        rendreAccueil($pdo, $erreurR3, 'erreur', $saisie, $dateJour);
        return;
    }

    $couverts = (int) trim($saisie['couverts']);

    $erreurR4 = validerR4($pdo, $saisie['date_debut'], $saisie['date_fin'], $couverts);
    if ($erreurR4 !== null) {
        rendreAccueil($pdo, $erreurR4, 'erreur', $saisie, $dateJour);
        return;
    }

    $prixMenu = obtenirPrixMenu($pdo, trim($saisie['menu']));
    $nbJours = compterJoursPeriode($saisie['date_debut'], $saisie['date_fin']);
    $montant = $prixMenu * $couverts * $nbJours;

    $stmt = $pdo->prepare(
        "INSERT INTO reservations (
            client, menu, couverts, date_debut, date_fin,
            montant, statut, date_reservation, date_annulation, remboursement
        ) VALUES (
            :client, :menu, :couverts, :date_debut, :date_fin,
            :montant, 'confirmee', :date_reservation, NULL, 0
        )"
    );
    $stmt->execute([
        ':client' => trim($saisie['client']),
        ':menu' => trim($saisie['menu']),
        ':couverts' => $couverts,
        ':date_debut' => trim($saisie['date_debut']),
        ':date_fin' => trim($saisie['date_fin']),
        ':montant' => $montant,
        ':date_reservation' => $dateJour,
    ]);

    rendreAccueil(
        $pdo,
        sprintf('Réservation enregistrée (%d jour(s), montant : %d Ar).', $nbJours, $montant),
        'succes',
        [],
        $dateJour
    );
});

Flight::start();