<?php
/**
 * Agenda & Événements du CSLMDB (Étape 3)
 * - Vue liste & vue calendrier mensuel
 * - Export .ics & lien Google Calendar
 * - Inscription membre / visiteur protégée par CSRF et rate limiting
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/fonctions.php';
require_once __DIR__ . '/includes/plateforme.php';
require_once __DIR__ . '/includes/modules/etape3_formation_agenda.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_etape3($mysqli);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Téléchargement .ics
if (isset($_GET['ics'])) {
    $ics_id = (int)$_GET['ics'];
    $st_ics = $mysqli->prepare("SELECT * FROM evenements WHERE id = ? LIMIT 1");
    if ($st_ics) {
        $st_ics->bind_param('i', $ics_id);
        $st_ics->execute();
        $ev = $st_ics->get_result()->fetch_assoc();
        $st_ics->close();
        if ($ev) {
            $dtStart = gmdate('Ymd\THis\Z', strtotime($ev['date_debut']));
            $dtEndTs = !empty($ev['date_fin']) ? strtotime($ev['date_fin']) : (strtotime($ev['date_debut']) + 7200);
            $dtEnd = gmdate('Ymd\THis\Z', $dtEndTs);
            $esc = static function ($s) {
                $s = str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", ""], (string)$s);
                return $s;
            };
            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: attachment; filename="cslmdb-evenement-' . $ics_id . '.ics"');
            echo "BEGIN:VCALENDAR\r\n";
            echo "VERSION:2.0\r\n";
            echo "PRODID:-//CSLMDB//Science & Innovation Ecosystem//FR\r\n";
            echo "BEGIN:VEVENT\r\n";
            echo "UID:cslmdb-evt-" . $ics_id . "@cslmdb.vercel.app\r\n";
            echo "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
            echo "DTSTART:" . $dtStart . "\r\n";
            echo "DTEND:" . $dtEnd . "\r\n";
            echo "SUMMARY:" . $esc($ev['titre']) . "\r\n";
            echo "LOCATION:" . $esc($ev['lieu']) . "\r\n";
            echo "DESCRIPTION:" . $esc($ev['description'] ?? '') . "\r\n";
            echo "END:VEVENT\r\n";
            echo "END:VCALENDAR\r\n";
            exit;
        }
    }
}

$membre_id = (!empty($_SESSION['utilisateur_id'])) ? (int)$_SESSION['utilisateur_id'] : 0;
$types_evt = cslmdb_evenement_types();

$msg_succes = '';
$msg_erreur = '';

// Inscription à un événement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'inscrire_evt') {
    if (!cslmdb_verifier_csrf($_POST['csrf_token'] ?? '')) {
        $msg_erreur = "Requête invalide (CSRF).";
    } elseif (!($rl = cslmdb_rate_limit_check($mysqli, 'evt_inscription', (string)$membre_id, 15, 900))['ok']) {
        $msg_erreur = "Trop de tentatives. Veuillez patienter quelques minutes.";
    } else {
        $eid = (int)($_POST['evenement_id'] ?? 0);
        $st_e = $mysqli->prepare("SELECT * FROM evenements WHERE id = ? LIMIT 1");
        $st_e->bind_param('i', $eid);
        $st_e->execute();
        $ev = $st_e->get_result()->fetch_assoc();
        $st_e->close();

        if (!$ev || $ev['statut'] === 'annule') {
            $msg_erreur = "Événement indisponible ou annulé.";
        } elseif (!$membre_id && !(int)$ev['ouvert_public']) {
            $msg_erreur = "Cet événement est réservé aux membres connectés.";
        } else {
            // Vérifier capacité
            $ok_places = true;
            if ((int)$ev['capacite_max'] > 0) {
                $st_c = $mysqli->prepare("SELECT COUNT(*) AS c FROM evenement_inscriptions WHERE evenement_id = ? AND statut != 'annule'");
                $st_c->bind_param('i', $eid);
                $st_c->execute();
                $c = (int)$st_c->get_result()->fetch_assoc()['c'];
                $st_c->close();
                if ($c >= (int)$ev['capacite_max']) $ok_places = false;
            }
            if (!$ok_places) {
                $msg_erreur = "Cet événement a atteint sa capacité maximale.";
            } elseif ($membre_id) {
                $st_in = $mysqli->prepare("INSERT INTO evenement_inscriptions (evenement_id, membre_id, statut) VALUES (?, ?, 'inscrit') ON DUPLICATE KEY UPDATE statut = 'inscrit'");
                $st_in->bind_param('ii', $eid, $membre_id);
                $st_in->execute();
                $st_in->close();
                $msg_succes = "Votre inscription à « " . $ev['titre'] . " » est enregistrée.";
            } else {
                $nom_v = trim((string)($_POST['nom_visiteur'] ?? ''));
                $email_v = trim((string)($_POST['email_visiteur'] ?? ''));
                if ($nom_v === '' || !filter_var($email_v, FILTER_VALIDATE_EMAIL)) {
                    $msg_erreur = "Veuillez indiquer votre nom complet et une adresse e-mail valide.";
                } else {
                    $st_in = $mysqli->prepare("INSERT INTO evenement_inscriptions (evenement_id, membre_id, nom_visiteur, email_visiteur, statut) VALUES (?, NULL, ?, ?, 'inscrit')");
                    $st_in->bind_param('iss', $eid, $nom_v, $email_v);
                    $st_in->execute();
                    $st_in->close();
                    $msg_succes = "Inscription confirmée pour « " . $ev['titre'] . " ».";
                }
            }
        }
    }
}

$vue = ($_GET['vue'] ?? 'liste') === 'calendrier' ? 'calendrier' : 'liste';
$filtre_type = trim((string)($_GET['type'] ?? ''));
$mois_param = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mois'] ?? '')) ? $_GET['mois'] : date('Y-m');

$where = ["statut != 'annule'"];
$params = [];
$types = '';
if ($filtre_type !== '' && isset($types_evt[$filtre_type])) {
    $where[] = "type_evenement = ?";
    $params[] = $filtre_type;
    $types .= 's';
}
if ($vue === 'calendrier') {
    $where[] = "DATE_FORMAT(date_debut, '%Y-%m') = ?";
    $params[] = $mois_param;
    $types .= 's';
}

$evenements = [];
$st = $mysqli->prepare("SELECT e.*, (SELECT COUNT(*) FROM evenement_inscriptions ei WHERE ei.evenement_id = e.id AND ei.statut != 'annule') AS nb_inscrits
                        FROM evenements e
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY e.date_debut ASC");
if ($st) {
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $evenements[] = $r;
    $st->close();
}

$mes_evt = [];
if ($membre_id) {
    $st_m = $mysqli->prepare("SELECT evenement_id FROM evenement_inscriptions WHERE membre_id = ? AND statut != 'annule'");
    $st_m->bind_param('i', $membre_id);
    $st_m->execute();
    $rm = $st_m->get_result();
    while ($r = $rm->fetch_assoc()) $mes_evt[(int)$r['evenement_id']] = true;
    $st_m->close();
}

$titre_page = "Agenda & Événements — CSLMDB";
include __DIR__ . '/includes/header.php';
?>

<div class="container py-5">
    <div class="row align-items-center mb-4 g-3">
        <div class="col-lg-8">
            <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-2 mb-2">
                <i class="fas fa-calendar-alt me-2"></i>Agenda Scientifique
            </span>
            <h1 class="display-6 fw-bold text-white mb-2">Agenda & Événements du CSLMDB</h1>
            <p class="text-secondary mb-0">
                Réunions, ateliers Academy, JDAS, compétitions et conférences scientifiques à Nioro du Rip et en ligne.
            </p>
        </div>
        <div class="col-lg-4 text-lg-end">
            <div class="btn-group">
                <a href="agenda.php?vue=liste<?= $filtre_type ? '&type=' . e($filtre_type) : '' ?>" class="btn <?= $vue === 'liste' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">
                    <i class="fas fa-list me-1"></i>Liste
                </a>
                <a href="agenda.php?vue=calendrier&mois=<?= e($mois_param) ?><?= $filtre_type ? '&type=' . e($filtre_type) : '' ?>" class="btn <?= $vue === 'calendrier' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">
                    <i class="fas fa-calendar me-1"></i>Calendrier
                </a>
            </div>
        </div>
    </div>

    <?php if ($msg_succes): ?>
        <div class="alert alert-success border-0 shadow-sm mb-4"><i class="fas fa-check-circle me-2"></i><?= e($msg_succes) ?></div>
    <?php endif; ?>
    <?php if ($msg_erreur): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4"><i class="fas fa-exclamation-triangle me-2"></i><?= e($msg_erreur) ?></div>
    <?php endif; ?>

    <!-- Filtres par type -->
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="agenda.php?vue=<?= e($vue) ?>&mois=<?= e($mois_param) ?>" class="btn btn-sm <?= $filtre_type === '' ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">Tous</a>
        <?php foreach ($types_evt as $k => $info): ?>
            <a href="agenda.php?vue=<?= e($vue) ?>&mois=<?= e($mois_param) ?>&type=<?= e($k) ?>" class="btn btn-sm <?= $filtre_type === $k ? 'btn-info text-dark fw-semibold' : 'btn-outline-light' ?>">
                <?= e($info['label']) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if ($vue === 'calendrier'):
        $ts_mois = strtotime($mois_param . '-01');
        $mois_prec = date('Y-m', strtotime('-1 month', $ts_mois));
        $mois_suiv = date('Y-m', strtotime('+1 month', $ts_mois));
        $nb_jours = (int)date('t', $ts_mois);
        $premier_jour_sem = (int)date('N', $ts_mois); // 1=Lundi .. 7=Dimanche
        $par_jour = [];
        foreach ($evenements as $ev) {
            $j = (int)date('j', strtotime($ev['date_debut']));
            $par_jour[$j][] = $ev;
        }
    ?>
        <div class="card card-glass mb-4">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <a href="agenda.php?vue=calendrier&mois=<?= e($mois_prec) ?>" class="btn btn-sm btn-outline-light"><i class="fas fa-chevron-left"></i></a>
                    <h2 class="h5 text-white mb-0 text-uppercase"><?= e(date('m / Y', $ts_mois)) ?></h2>
                    <a href="agenda.php?vue=calendrier&mois=<?= e($mois_suiv) ?>" class="btn btn-sm btn-outline-light"><i class="fas fa-chevron-right"></i></a>
                </div>
                <div class="table-responsive">
                    <table class="table table-dark table-bordered align-top mb-0" style="table-layout: fixed;">
                        <thead>
                            <tr class="text-center text-info small">
                                <th>Lun</th><th>Mar</th><th>Mer</th><th>Jeu</th><th>Ven</th><th>Sam</th><th>Dim</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $jour = 1;
                            $cell = 1;
                            while ($jour <= $nb_jours):
                                echo '<tr>';
                                for ($col = 1; $col <= 7; $col++):
                                    if ($cell < $premier_jour_sem || $jour > $nb_jours) {
                                        echo '<td class="bg-black bg-opacity-25" style="height: 95px;"></td>';
                                    } else {
                                        $est_auj = ($mois_param . '-' . str_pad((string)$jour, 2, '0', STR_PAD_LEFT)) === date('Y-m-d');
                                        echo '<td style="height: 95px;" class="' . ($est_auj ? 'border-info' : '') . '">';
                                        echo '<div class="small fw-bold ' . ($est_auj ? 'text-info' : 'text-secondary') . '">' . $jour . '</div>';
                                        if (!empty($par_jour[$jour])) {
                                            foreach ($par_jour[$jour] as $ev) {
                                                echo '<div class="badge bg-info text-dark text-wrap text-start w-100 mt-1 fw-normal">'
                                                    . e(date('H:i', strtotime($ev['date_debut']))) . ' · ' . e(tronquerTexte($ev['titre'], 24))
                                                    . '</div>';
                                            }
                                        }
                                        echo '</td>';
                                        $jour++;
                                    }
                                    $cell++;
                                endfor;
                                echo '</tr>';
                            endwhile;
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Liste des événements -->
    <?php if (empty($evenements)): ?>
        <div class="card card-glass text-center p-5">
            <i class="fas fa-calendar-times fa-3x text-info opacity-50 mb-3"></i>
            <h2 class="h5 text-white">Aucun événement programmé pour ces critères</h2>
            <p class="text-secondary mb-0">Consultez régulièrement cette page ou activez la vue liste pour suivre nos activités.</p>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($evenements as $ev):
                $eid = (int)$ev['id'];
                $t_info = $types_evt[$ev['type_evenement']] ?? ['label' => $ev['type_evenement'], 'color' => '#64ffda'];
                $gcal_dates = gmdate('Ymd\THis\Z', strtotime($ev['date_debut'])) . '/' . gmdate('Ymd\THis\Z', !empty($ev['date_fin']) ? strtotime($ev['date_fin']) : strtotime($ev['date_debut']) + 7200);
                $gcal_url = 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' . rawurlencode($ev['titre']) . '&dates=' . $gcal_dates . '&location=' . rawurlencode($ev['lieu']) . '&details=' . rawurlencode($ev['description'] ?? '');
                $deja_inscrit = isset($mes_evt[$eid]);
            ?>
                <div class="col-md-6">
                    <div class="card card-glass h-100">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25"><?= e($t_info['label']) ?></span>
                                <?php if ($ev['statut'] === 'modifie'): ?>
                                    <span class="badge bg-warning text-dark">Horaire/Lieu modifié</span>
                                <?php endif; ?>
                            </div>
                            <h2 class="h5 fw-bold text-white mb-2"><?= e($ev['titre']) ?></h2>
                            <p class="text-secondary small flex-grow-1"><?= nl2br(e($ev['description'] ?? '')) ?></p>

                            <div class="small text-light opacity-75 mb-3">
                                <div><i class="fas fa-clock text-info me-2"></i><?= e(date('d/m/Y à H:i', strtotime($ev['date_debut']))) ?></div>
                                <div><i class="fas fa-map-marker-alt text-info me-2"></i><?= e($ev['lieu']) ?></div>
                                <div><i class="fas fa-users text-info me-2"></i><?= (int)$ev['nb_inscrits'] ?> inscrit(s)<?= (int)$ev['capacite_max'] > 0 ? ' / ' . (int)$ev['capacite_max'] : '' ?></div>
                            </div>

                            <div class="d-flex flex-wrap gap-2 mt-auto">
                                <a href="agenda.php?ics=<?= $eid ?>" class="btn btn-sm btn-outline-light"><i class="fas fa-download me-1"></i>.ics</a>
                                <a href="<?= e($gcal_url) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info"><i class="fas fa-calendar-plus me-1"></i>Google Agenda</a>

                                <?php if ($deja_inscrit): ?>
                                    <span class="badge bg-success align-self-center px-3 py-2"><i class="fas fa-check me-1"></i>Inscrit</span>
                                <?php elseif ($membre_id): ?>
                                    <form method="POST" class="d-inline">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="inscrire_evt">
                                        <input type="hidden" name="evenement_id" value="<?= $eid ?>">
                                        <button type="submit" class="btn btn-sm btn-info text-dark fw-semibold">S'inscrire</button>
                                    </form>
                                <?php elseif ((int)$ev['ouvert_public']): ?>
                                    <button type="button" class="btn btn-sm btn-info text-dark fw-semibold" data-bs-toggle="collapse" data-bs-target="#evtVisiteur<?= $eid ?>">
                                        S'inscrire (visiteur)
                                    </button>
                                <?php else: ?>
                                    <a href="connexion.php?redirect=agenda.php" class="btn btn-sm btn-outline-warning">Connexion requise</a>
                                <?php endif; ?>
                            </div>

                            <?php if (!$membre_id && (int)$ev['ouvert_public']): ?>
                                <div class="collapse mt-3" id="evtVisiteur<?= $eid ?>">
                                    <form method="POST" class="p-3 rounded bg-dark bg-opacity-50 border border-secondary border-opacity-25">
                                        <?= cslmdb_csrf_input() ?>
                                        <input type="hidden" name="action" value="inscrire_evt">
                                        <input type="hidden" name="evenement_id" value="<?= $eid ?>">
                                        <div class="row g-2">
                                            <div class="col-sm-6">
                                                <input type="text" name="nom_visiteur" required class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Votre nom complet">
                                            </div>
                                            <div class="col-sm-6">
                                                <input type="email" name="email_visiteur" required class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Votre e-mail">
                                            </div>
                                            <div class="col-12">
                                                <button type="submit" class="btn btn-sm btn-success w-100">Confirmer l'inscription</button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
