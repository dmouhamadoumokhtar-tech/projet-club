<?php
/**
 * Info-LMDB — Dossier de Présentation Officiel pour la Direction du Lycée Maba Diakhou Ba
 * Laboratoire Numérique du CSLMDB · Proposition structurée & prête à imprimer en PDF.
 */

require_once 'includes/db.php';
require_once 'includes/fonctions.php';
require_once 'includes/plateforme.php';

cslmdb_assurer_schema_phase1($mysqli);
cslmdb_assurer_schema_info_lmdb($mysqli);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$titre_page = "Info-LMDB — Dossier Direction";
require_once 'includes/header.php';
?>

<style>
.dossier-section {
    margin-bottom: 2rem;
}
.dossier-num {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    background: rgba(100, 255, 218, 0.14);
    border: 1px solid rgba(100, 255, 218, 0.45);
    color: #64ffda;
    font-family: 'Space Mono', monospace;
    font-weight: 700;
    font-size: 0.85rem;
    margin-right: 0.6rem;
}
.timeline-step-card {
    background: rgba(10, 25, 47, 0.65);
    border: 1px solid rgba(100, 255, 218, 0.18);
    border-radius: 12px;
    padding: 1rem 1.1rem;
    height: 100%;
}
.option-card {
    background: rgba(15, 23, 42, 0.72);
    border: 1px solid rgba(125, 211, 252, 0.25);
    border-radius: 14px;
    padding: 1.4rem;
    height: 100%;
}
.option-card.recommended {
    border: 1.5px solid #64ffda;
    background: linear-gradient(160deg, rgba(14, 165, 233, 0.14), rgba(10, 25, 47, 0.88));
}
.mail-preview-box {
    background: #0b172a;
    border-left: 3px solid #64ffda;
    border-radius: 8px;
    padding: 0.85rem 1rem;
    font-size: 0.86rem;
    color: #cbd5e1;
}

@media print {
    header.header-glass, footer, .no-print, .btn, nav {
        display: none !important;
    }
    body, .main-content {
        background: #ffffff !important;
        color: #111827 !important;
        padding: 0 !important;
        margin: 0 !important;
    }
    .card-glass, .timeline-step-card, .option-card, .mail-preview-box {
        background: #ffffff !important;
        color: #111827 !important;
        border: 1px solid #cbd5e1 !important;
        box-shadow: none !important;
        break-inside: avoid;
    }
    .text-white, .text-light, .text-secondary, .text-muted, h1, h2, h3, h4, h5 {
        color: #0f172a !important;
    }
    .text-accent, .text-info {
        color: #0369a1 !important;
    }
    table {
        color: #111827 !important;
    }
    .table-dark {
        --bs-table-bg: #f8fafc !important;
        --bs-table-color: #0f172a !important;
    }
}
</style>

<div class="container py-4">
    <!-- En-tête exécutif -->
    <div class="card-glass p-4 p-md-5 mb-4" style="border: 1px solid rgba(100, 255, 218, 0.3);">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <img src="assets/logo-cslmdb.png" alt="Logo CSLMDB" style="width:42px;height:42px;border-radius:50%;background:#fff;padding:2px;">
                    <span class="text-mono text-accent small fw-bold">LABORATOIRE NUMÉRIQUE DU CSLMDB • PROPOSITION À VALIDER</span>
                </div>
                <h1 class="h2 text-white fw-bold mb-2">Projet Info-LMDB : Portail d'information scolaire du Lycée Maba Diakhou Ba</h1>
                <p class="text-secondary mb-0" style="max-width: 780px;">
                    Dispositif léger conçu d'abord pour le smartphone, complété par un tableau d'affichage numérique dans le hall du lycée, pour diffuser de façon fiable les alertes urgentes, notes de service, examens, emplois du temps et activités de tous les clubs.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2 no-print">
                <button type="button" onclick="window.print()" class="btn btn-accent rounded-pill px-4">
                    <i class="fas fa-print me-2"></i>Imprimer / PDF
                </button>
                <a href="info-lmdb.php" class="btn btn-glass rounded-pill px-3">
                    <i class="fas fa-external-link-alt me-1"></i>Voir le portail actif
                </a>
                <a href="info-lmdb-ecran.php" class="btn btn-outline-info rounded-pill px-3">
                    <i class="fas fa-tv me-1"></i>Voir l'écran du Hall
                </a>
            </div>
        </div>
    </div>

    <!-- 1. En bref & Périmètre V1 / V2 -->
    <div class="row g-4 dossier-section">
        <div class="col-lg-5">
            <div class="card-glass p-4 h-100">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">1</span>En bref &amp; Objectif</h2>
                <p class="small text-secondary">
                    <strong>Info-LMDB appartient à tout le lycée</strong>, et non au seul Club Scientifique. Chaque élève peut consulter les informations librement sans compte, même sur une connexion 3G faible.
                </p>
                <p class="small text-secondary mb-3">
                    Il complète <a href="https://www.wearetech.africa/fr/fils/actualites/tech/le-senegal-deploie-planete-3-une-plateforme-numerique-de-gestion-scolaire" target="_blank" rel="noopener noreferrer" class="text-accent">PLANETE</a> (notes, absences et bulletins du ministère) sans jamais faire double emploi, et s'inspire de l'organisation de vie scolaire de PRONOTE.
                </p>
                <div class="p-3 rounded-3 small" style="background: rgba(100,255,218,0.08); border: 1px solid rgba(100,255,218,0.22);">
                    <strong class="text-accent d-block mb-1">Approche progressive :</strong>
                    Livrer d'abord une <strong>Version 1 simple, rapide et testée avec l'administration</strong>, puis étendre par étapes après validation pilote.
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card-glass p-4 h-100">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">2</span>Contenu de la Version 1 vs Version 2</h2>
                <div class="table-responsive">
                    <table class="table table-dark table-sm align-middle mb-0" style="background:transparent;">
                        <thead>
                            <tr>
                                <th class="text-accent">Inclus en Version 1 (déjà opérationnel)</th>
                                <th class="text-info">Reporté en Version 2</th>
                            </tr>
                        </thead>
                        <tbody class="small">
                            <tr><td>Alertes urgentes avec expiration automatique (18h par défaut)</td><td>Emplois du temps affichés en tableau HTML natif</td></tr>
                            <tr><td>Annonces filtrées par catégorie, niveau, classe et club</td><td>Notifications push navigateur / téléphone</td></tr>
                            <tr><td>Emplois du temps officiels en PDF ou image (taille affichée)</td><td>Statistiques détaillées de consultation</td></tr>
                            <tr><td>Bouton de partage direct vers groupes WhatsApp</td><td>Gestion autonome avancée des comptes clubs</td></tr>
                            <tr><td>Écran numérique du hall avec horloge, reconnexion auto &amp; QR code</td><td>Calendrier de devoirs &amp; espace orientation Campusen</td></tr>
                            <tr><td>Espace d'administration sécurisé &amp; cache connexion faible</td><td>Cahier de textes &amp; sondages</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- 3. Architecture visuelle SVG -->
    <div class="card-glass p-4 dossier-section">
        <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">3</span>Architecture de diffusion Info-LMDB</h2>
        <div class="text-center overflow-auto">
            <svg viewBox="0 0 860 200" width="100%" style="max-width: 820px; height: auto;" role="img" aria-label="Architecture Info-LMDB">
                <rect x="10" y="35" width="210" height="130" rx="14" fill="#0f294a" stroke="#64ffda" stroke-width="1.5"/>
                <text x="115" y="68" text-anchor="middle" fill="#64ffda" font-size="13" font-weight="bold">ADMINISTRATION &amp; CLUBS</text>
                <text x="115" y="94" text-anchor="middle" fill="#e2e8f0" font-size="11">Censeur, Surveillance</text>
                <text x="115" y="114" text-anchor="middle" fill="#e2e8f0" font-size="11">Chargés comm. des clubs</text>
                <text x="115" y="138" text-anchor="middle" fill="#94a3b8" font-size="10">Publication &lt; 2 min sur mobile</text>

                <line x1="220" y1="100" x2="295" y2="100" stroke="#64ffda" stroke-width="2" stroke-dasharray="4 3"/>
                <polygon points="295,94 307,100 295,106" fill="#64ffda"/>

                <rect x="307" y="25" width="240" height="150" rx="14" fill="#091d36" stroke="#38bdf8" stroke-width="2"/>
                <text x="427" y="58" text-anchor="middle" fill="#38bdf8" font-size="14" font-weight="bold">SOCLE INFO-LMDB</text>
                <text x="427" y="84" text-anchor="middle" fill="#ffffff" font-size="11">Base relationnelle sécurisée + Audit</text>
                <text x="427" y="105" text-anchor="middle" fill="#ffffff" font-size="11">Rôles cloisonnés (RBAC serveur)</text>
                <text x="427" y="126" text-anchor="middle" fill="#ffffff" font-size="11">Pièces jointes PDF/Img (&lt;= 2 Mo)</text>
                <text x="427" y="150" text-anchor="middle" fill="#64ffda" font-size="10">Zéro nom d'élève public</text>

                <line x1="547" y1="60" x2="625" y2="45" stroke="#38bdf8" stroke-width="2"/>
                <line x1="547" y1="100" x2="625" y2="100" stroke="#64ffda" stroke-width="2"/>
                <line x1="547" y1="140" x2="625" y2="155" stroke="#fbbf24" stroke-width="2"/>

                <rect x="625" y="15" width="220" height="48" rx="10" fill="#102a49" stroke="#38bdf8"/>
                <text x="735" y="38" text-anchor="middle" fill="#ffffff" font-size="12" font-weight="bold">Portail Mobile + Cache</text>
                <text x="735" y="54" text-anchor="middle" fill="#94a3b8" font-size="10">Sans compte • Partage WhatsApp</text>

                <rect x="625" y="76" width="220" height="48" rx="10" fill="#102a49" stroke="#64ffda"/>
                <text x="735" y="99" text-anchor="middle" fill="#ffffff" font-size="12" font-weight="bold">Écran Numérique du Hall</text>
                <text x="735" y="115" text-anchor="middle" fill="#94a3b8" font-size="10">Horloge • Reconnexion • QR Code</text>

                <rect x="625" y="137" width="220" height="48" rx="10" fill="#102a49" stroke="#fbbf24"/>
                <text x="735" y="160" text-anchor="middle" fill="#ffffff" font-size="12" font-weight="bold">Diffusion E-mail ciblée</text>
                <text x="735" y="176" text-anchor="middle" fill="#94a3b8" font-size="10">Double opt-in • Lien désinscription</text>
            </svg>
        </div>
    </div>

    <!-- 4. Rôles, Règles de publication & Modèle -->
    <div class="row g-4 dossier-section">
        <div class="col-lg-6">
            <div class="card-glass p-4 h-100">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">4</span>Rôles, Droits &amp; Confidentialité</h2>
                <ul class="small text-secondary ps-3 mb-3" style="line-height: 1.7;">
                    <li><strong class="text-white">Public (élèves &amp; parents) :</strong> lecture des annonces actives et emplois du temps sans compte.</li>
                    <li><strong class="text-white">Responsable de club :</strong> publie uniquement les annonces de <em>son</em> club, sans droit d'alerte urgente.</li>
                    <li><strong class="text-white">Administration (Censeur, Surveillance) :</strong> publie toutes les notes, alertes urgentes et emplois du temps.</li>
                    <li><strong class="text-white">Équipe technique CSLMDB :</strong> maintenance, sauvegardes et revue des accès à chaque rentrée.</li>
                </ul>
                <div class="small text-light p-3 rounded-3" style="background: rgba(255,255,255,0.04);">
                    <strong>Règles strictes :</strong> aucune inscription publique admin ; droits contrôlés côté serveur ; aucun nom d'élève dans une annonce publique (ex. : <em>« Les délégués de TS2 sont attendus au bureau du Censeur »</em>).
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card-glass p-4 h-100">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">5</span>Règles de publication &amp; Fiabilité</h2>
                <ul class="small text-secondary ps-3 mb-0" style="line-height: 1.7;">
                    <li><strong class="text-white">Alertes urgentes à expiration :</strong> fixée par défaut à <strong>18h00 le jour même</strong> (ou date choisie après 18h00). Expirées = archivées hors vue publique, toujours consultables par l'admin.</li>
                    <li><strong class="text-white">Liste normalisée des classes :</strong> évite les doublons (2nde, 1ère, TS1, TS2, TL', TL1, TL2…).</li>
                    <li><strong class="text-white">Pièces jointes maîtrisées :</strong> PDF ou image (objectif <strong>500 Ko</strong>, max <strong>2 Mo</strong>), taille affichée avant téléchargement.</li>
                    <li><strong class="text-white">Connexion faible :</strong> cache local sur le smartphone + heure de dernière mise à jour sur le portail et sur l'écran du hall.</li>
                    <li><strong class="text-white">Sauvegardes hebdomadaires :</strong> copie régulière de la base et des documents par les référents CSLMDB.</li>
                </ul>
            </div>
        </div>
    </div>

    <!-- 6. Arbitrage Direction : Les 2 options pour les notifications par e-mail -->
    <div class="card-glass p-4 p-md-5 dossier-section" style="border: 1.5px solid rgba(56, 189, 248, 0.4);">
        <div class="mb-4">
            <span class="badge bg-info text-dark fw-bold mb-2">POINT DE DÉCISION POUR LA DIRECTION</span>
            <h2 class="h4 text-white fw-bold mb-1"><span class="dossier-num">6</span>Notifications par e-mail : deux formules à trancher</h2>
            <p class="small text-secondary mb-0">
                Dans les deux formules, l'élève saisit son adresse e-mail, choisit sa classe, confirme via un lien reçu par e-mail et peut se désinscrire en un clic. La liste des adresses n'est jamais publique.
            </p>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-lg-6">
                <div class="option-card recommended">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-success">OPTION A — RECOMMANDÉE EN V1</span>
                        <span class="small text-accent fw-semibold">Maîtrise totale</span>
                    </div>
                    <h3 class="h5 text-white fw-bold mb-2">Envoi sur décision explicite de l'administration (par classe)</h3>
                    <ul class="small text-secondary ps-3 mb-3" style="line-height: 1.65;">
                        <li>Déjà intégrée au formulaire admin avec une case <strong>« Envoyer aussi par e-mail » décochée par défaut</strong>.</li>
                        <li>L'administrateur coche les classes destinataires (ex. TS1, TS2) ou « Toutes les classes » pour une urgence générale.</li>
                        <li>Le <strong>nombre exact de destinataires</strong> s'affiche avant confirmation ; aucune modification ultérieure ne renvoie le mail sans nouvelle action.</li>
                        <li>Évite tout dépassement de quota journalier (ex. 300 e-mails/jour en offre gratuite) et évite d'inonder les élèves.</li>
                    </ul>
                    <div class="mail-preview-box">
                        <div class="fw-bold text-white mb-1">Modèle envoyé :</div>
                        <div><strong>Objet :</strong> [Info-LMDB] TS1 : nouveau message urgent</div>
                        <div>Lien direct vers le portail + lien individuel « Se désinscrire ».</div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="option-card">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-secondary">OPTION B — EXTENSION V2</span>
                        <span class="small text-info fw-semibold">Automatisation avancée</span>
                    </div>
                    <h3 class="h5 text-white fw-bold mb-2">Envoi automatique (urgence immédiate + résumé quotidien)</h3>
                    <ul class="small text-secondary ps-3 mb-3" style="line-height: 1.65;">
                        <li><strong>Annonce urgente :</strong> envoi automatique immédiat dès publication aux abonnés concernés.</li>
                        <li><strong>Annonce normale :</strong> regroupée dans un <strong>e-mail résumé envoyé une fois par jour</strong> selon la classe et les catégories choisies par l'élève.</li>
                        <li>Nécessite un <strong>quota d'envoi supérieur à 300 e-mails/jour</strong> si plus de 150–200 élèves s'abonnent, ainsi qu'un nom de domaine authentifié (SPF/DKIM) et la validation préalable des règles CDP/parents pour les mineurs.</li>
                    </ul>
                    <div class="mail-preview-box">
                        <div class="fw-bold text-white mb-1">Recommandation technique :</div>
                        <div>Démarrer dès la V1 avec l'<strong>Option A</strong>, mesurer la consultation réelle pendant le test pilote, puis activer le résumé quotidien (<strong>Option B</strong>) si le besoin est confirmé.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 7. Planning 6 semaines & Critères de réussite -->
    <div class="card-glass p-4 dossier-section">
        <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">7</span>Feuille de route sur 6 semaines &amp; Critères de réussite</h2>
        <div class="row row-cols-1 row-cols-md-3 row-cols-lg-6 g-3 mb-4">
            <?php
            $semaines = [
                ['S1', 'Validation & Maquettes', 'Périmètre et responsables confirmés avec la direction'],
                ['S2', 'Base & Sécurité RBAC', 'Droits testés pour chaque rôle et table classes/clubs'],
                ['S3', 'Portail & Admin', 'Publication d\'annonces de bout en bout validée'],
                ['S4', 'Hall, EDT & E-mails', 'Écran du hall, emplois du temps et mode hors-ligne'],
                ['S5', 'Test Pilote', 'Pilote terrain avec surveillants et délégués de classes'],
                ['S6', 'Lancement Officiel', 'Corrections, guide écrit et remise à la direction'],
            ];
            foreach ($semaines as $s): ?>
                <div class="col">
                    <div class="timeline-step-card">
                        <span class="badge bg-info text-dark font-monospace mb-2"><?php echo e($s[0]); ?></span>
                        <div class="fw-bold text-white small mb-1"><?php echo e($s[1]); ?></div>
                        <div class="text-secondary" style="font-size:0.78rem;"><?php echo e($s[2]); ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="row g-3 text-center">
            <div class="col-md-4">
                <div class="p-3 rounded-3" style="background: rgba(15,23,42,0.65); border: 1px solid rgba(100,255,218,0.2);">
                    <div class="h4 text-accent fw-bold mb-1">&lt; 2 min</div>
                    <div class="small text-secondary">Pour publier une alerte depuis un téléphone</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded-3" style="background: rgba(15,23,42,0.65); border: 1px solid rgba(100,255,218,0.2);">
                    <div class="h4 text-accent fw-bold mb-1">&lt; 500 Ko / 3 s</div>
                    <div class="small text-secondary">Chargement mobile rapide en 3G/4G</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded-3" style="background: rgba(15,23,42,0.65); border: 1px solid rgba(100,255,218,0.2);">
                    <div class="h4 text-accent fw-bold mb-1">&ge; 50 %</div>
                    <div class="small text-secondary">Des délégués de classe actifs chaque semaine en pilote</div>
                </div>
            </div>
        </div>
    </div>

    <!-- 8. Réponses aux objections & Décisions demandées -->
    <div class="row g-4 mb-5">
        <div class="col-lg-7">
            <div class="card-glass p-4 h-100">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">8</span>Réponses aux questions pratiques</h2>
                <div class="table-responsive">
                    <table class="table table-dark table-sm align-middle mb-0" style="background:transparent;">
                        <thead><tr><th class="text-warning">Situation possible</th><th class="text-accent">Réponse prévue</th></tr></thead>
                        <tbody class="small">
                            <tr><td>« Je n'ai pas de smartphone »</td><td>Écran numérique dans le hall + relais par les délégués de classe</td></tr>
                            <tr><td>« La connexion est mauvaise »</td><td>Pages ultra-légères + dernières annonces gardées en mémoire</td></tr>
                            <tr><td>« Je ne lis pas mes e-mails »</td><td>Partage WhatsApp en 1 clic vers les groupes de classe</td></tr>
                            <tr><td>« L'information est-elle fiable ? »</td><td>Comptes autorisés uniquement, auteur et date affichés</td></tr>
                            <tr><td>« Doublon avec PLANETE ? »</td><td>Notes et bulletins restent exclusivement sur PLANETE</td></tr>
                            <tr><td>« Pérennité après départ des élèves ? »</td><td>Guide d'exploitation, enseignant référent et passation annuelle</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card-glass p-4 h-100" style="border: 1.5px solid #64ffda;">
                <h2 class="h5 text-white fw-bold mb-3"><span class="dossier-num">9</span>4 Décisions demandées à la Direction</h2>
                <ol class="small text-light ps-3 mb-4" style="line-height: 1.8;">
                    <li><strong>Autoriser</strong> le lancement du projet et le test pilote au lycée.</li>
                    <li><strong>Désigner</strong> les personnes habilitées côté administration (Censeur, Surveillance générale) et choisir l'option e-mail (A ou B).</li>
                    <li><strong>Préciser</strong> l'équipement et la logistique pour l'écran du hall (écran, boîtier, alimentation, connexion).</li>
                    <li><strong>Valider</strong> les obligations liées aux données personnelles auprès de la <strong>CDP</strong> et pour les élèves mineurs.</li>
                </ol>
                <div class="small text-muted border-top border-secondary border-opacity-25 pt-3">
                    Document établi par le Laboratoire Numérique du CSLMDB — Lycée Maba Diakhou Ba (Nioro du Rip).
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
