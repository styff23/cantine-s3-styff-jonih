<?php

declare(strict_types=1);


require __DIR__ . '/../vendor/autoload.php';

use App\Database;

Flight::set('flight.views.path', __DIR__ . '/../views');

// Page d'accueil : formulaire de réservation et liste des réservations.
Flight::route('GET /', function () {
    $pdo = Database::connexion();

    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => null,        // texte affiché en haut de page
        'type' => 'succes',       // 'succes' ou 'erreur'
        'saisie' => [],           // valeurs à remettre dans le formulaire
        'dateJour' => '2026-03-02',
    ]);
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

Flight::start();
