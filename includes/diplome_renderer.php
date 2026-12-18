<?php
/**
 * Moteur de rendu graphique haute couture des 5 modèles A4 Paysage
 * de diplômes et attestations du CSLMDB.
 *
 * Chaque modèle possède sa propre identité visuelle (palette, bordure SVG,
 * guilloché, rosaces, sceau officiel), tout en conservant une cohérence
 * institutionnelle commune.
 */

require_once __DIR__ . '/modules/diplomes.php';

if (!function_exists('cslmdb_diplome_css_base')) {
    /**
     * Retourne les styles CSS communs et spécifiques aux 5 modèles A4 Paysage (297mm x 210mm).
     */
    function cslmdb_diplome_css_base() {
        return <<<'CSS'
@import url('https://fonts.googleapis.com/css2?family=Cinzel:wght@500;600;700;800&family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,400;1,600&family=EB+Garamond:ital,wght@0,400;0,500;0,600;1,400&family=Pinyon+Script&family=Space+Mono:wght@400;700&display=swap');

.cslmdb-cert-sheet {
    position: relative;
    width: 297mm;
    height: 210mm;
    box-sizing: border-box;
    overflow: hidden;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
    user-select: none;
}

.cslmdb-cert-sheet * {
    box-sizing: border-box;
}

.cslmdb-cert-svg-bg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    z-index: 1;
}

.cslmdb-cert-inner {
    position: relative;
    z-index: 3;
    width: 100%;
    height: 100%;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding: 15mm 20mm 13mm 20mm;
}

.cslmdb-cert-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}

.cslmdb-cert-brand {
    display: flex;
    align-items: center;
    gap: 12px;
}

.cslmdb-cert-logo-wrap {
    width: 56px;
    height: 56px;
    border-radius: 50%;
    background: #ffffff;
    padding: 3px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.12);
}

.cslmdb-cert-logo-wrap img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    border-radius: 50%;
}

.cslmdb-cert-inst {
    font-family: 'Cinzel', serif;
    font-size: 10.5pt;
    font-weight: 700;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    line-height: 1.25;
}

.cslmdb-cert-subinst {
    font-family: 'EB Garamond', serif;
    font-size: 9pt;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    opacity: 0.85;
    margin-top: 2px;
}

.cslmdb-cert-motto {
    text-align: right;
    font-family: 'Cinzel', serif;
    font-size: 7.8pt;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    line-height: 1.5;
}

.cslmdb-cert-body {
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    flex: 1 1 auto;
    padding: 4mm 6mm;
}

.cslmdb-cert-latin {
    font-family: 'Cinzel', serif;
    font-size: 8.5pt;
    letter-spacing: 0.28em;
    text-transform: uppercase;
    margin-bottom: 3px;
}

.cslmdb-cert-title {
    font-family: 'Cinzel', serif;
    font-size: 27pt;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    line-height: 1.12;
    margin: 0;
}

.cslmdb-cert-divider {
    width: 180px;
    height: 14px;
    margin: 6px auto 8px auto;
    display: flex;
    align-items: center;
    justify-content: center;
}

.cslmdb-cert-premise {
    font-family: 'Cormorant Garamond', serif;
    font-style: italic;
    font-size: 13.5pt;
    font-weight: 600;
    letter-spacing: 0.03em;
    margin-bottom: 2px;
}

.cslmdb-cert-recipient {
    font-family: 'Pinyon Script', cursive;
    font-size: 40pt;
    line-height: 1.08;
    margin: 2px 0 4px 0;
    padding: 0 12px;
    max-width: 100%;
    word-break: break-word;
}

.cslmdb-cert-recipient-rule {
    width: 58%;
    max-width: 430px;
    height: 1.2px;
    margin: 0 auto 7px auto;
}

.cslmdb-cert-qualite {
    font-family: 'Cinzel', serif;
    font-size: 9pt;
    font-weight: 600;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    margin-bottom: 8px;
}

.cslmdb-cert-citation {
    font-family: 'EB Garamond', serif;
    font-size: 12.2pt;
    line-height: 1.52;
    max-width: 215mm;
    margin: 0 auto;
    text-align: center;
}

.cslmdb-cert-footer {
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: end;
    gap: 16px;
    padding-top: 4mm;
}

.cslmdb-cert-meta-left {
    display: flex;
    align-items: flex-end;
    gap: 10px;
}

.cslmdb-cert-qr-box {
    width: 58px;
    height: 58px;
    padding: 4px;
    background: #ffffff;
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.cslmdb-cert-meta-lines {
    font-family: 'EB Garamond', serif;
    font-size: 9.2pt;
    line-height: 1.38;
    text-align: left;
}

.cslmdb-cert-ref {
    font-family: 'Space Mono', monospace;
    font-size: 7.4pt;
    letter-spacing: 0.04em;
    margin-top: 2px;
}

.cslmdb-cert-seal-wrap {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 6px;
}

.cslmdb-cert-sign-right {
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    position: relative;
}

.cslmdb-cert-cachet-overlay {
    position: absolute;
    bottom: 24px;
    left: 10px;
    opacity: 0.78;
    pointer-events: none;
    transform: rotate(-10deg);
}

.cslmdb-cert-sign-line {
    width: 195px;
    height: 1px;
    margin: 26px auto 5px auto;
}

.cslmdb-cert-sign-name {
    font-family: 'Cinzel', serif;
    font-size: 9.2pt;
    font-weight: 700;
    letter-spacing: 0.06em;
}

.cslmdb-cert-sign-role {
    font-family: 'EB Garamond', serif;
    font-size: 8.8pt;
    font-style: italic;
    opacity: 0.88;
}

/* =========================================================
   1. ATTESTATION DE PARTICIPATION — Sobre, Bleu Nuit & Or
   ========================================================= */
.cslmdb-theme-participation {
    background: #FCFBF7;
    color: #0B1D3A;
}
.cslmdb-theme-participation .cslmdb-cert-logo-wrap { border: 1.5px solid #B8964A; }
.cslmdb-theme-participation .cslmdb-cert-inst { color: #0B1D3A; }
.cslmdb-theme-participation .cslmdb-cert-motto { color: #1D6F8A; }
.cslmdb-theme-participation .cslmdb-cert-latin { color: #B8964A; }
.cslmdb-theme-participation .cslmdb-cert-title { color: #0B1D3A; font-size: 25pt; }
.cslmdb-theme-participation .cslmdb-cert-premise { color: #1D6F8A; }
.cslmdb-theme-participation .cslmdb-cert-recipient { color: #0B1D3A; }
.cslmdb-theme-participation .cslmdb-cert-recipient-rule { background: linear-gradient(90deg, transparent, #B8964A, transparent); }
.cslmdb-theme-participation .cslmdb-cert-qualite { color: #4A5568; }
.cslmdb-theme-participation .cslmdb-cert-citation { color: #1E293B; }
.cslmdb-theme-participation .cslmdb-cert-qr-box { border: 1px solid #CBD5E1; }
.cslmdb-theme-participation .cslmdb-cert-ref { color: #1D6F8A; }
.cslmdb-theme-participation .cslmdb-cert-sign-line { background: #0B1D3A; }

/* =========================================================
   2. DIPLÔME DE MÉRITE — Émeraude Souverain & Or Antique
   ========================================================= */
.cslmdb-theme-merite {
    background: radial-gradient(circle at 50% 45%, #FCFBF5 0%, #F4EFE2 100%);
    color: #123524;
}
.cslmdb-theme-merite .cslmdb-cert-logo-wrap { border: 2px solid #C5A059; }
.cslmdb-theme-merite .cslmdb-cert-inst { color: #123524; }
.cslmdb-theme-merite .cslmdb-cert-motto { color: #8A6B2E; }
.cslmdb-theme-merite .cslmdb-cert-latin { color: #9A7B38; }
.cslmdb-theme-merite .cslmdb-cert-title { color: #123524; }
.cslmdb-theme-merite .cslmdb-cert-premise { color: #7C6026; }
.cslmdb-theme-merite .cslmdb-cert-recipient { color: #0F2B1D; }
.cslmdb-theme-merite .cslmdb-cert-recipient-rule { background: linear-gradient(90deg, transparent, #123524, #C5A059, #123524, transparent); }
.cslmdb-theme-merite .cslmdb-cert-qualite { color: #1F5138; }
.cslmdb-theme-merite .cslmdb-cert-citation { color: #1E2E26; }
.cslmdb-theme-merite .cslmdb-cert-qr-box { border: 1.5px solid #C5A059; }
.cslmdb-theme-merite .cslmdb-cert-ref { color: #123524; }
.cslmdb-theme-merite .cslmdb-cert-sign-line { background: #123524; }

/* =========================================================
   3. DIPLÔME D'HONNEUR — Pourpre Académique & Or Royal
   ========================================================= */
.cslmdb-theme-honneur {
    background: radial-gradient(circle at center, #FFFDF9 0%, #F6F1E7 100%);
    color: #2B1216;
}
.cslmdb-theme-honneur .cslmdb-cert-logo-wrap { border: 2px solid #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-inst { color: #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-motto { color: #9B7729; }
.cslmdb-theme-honneur .cslmdb-cert-latin { color: #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-title { color: #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-premise { color: #7E5E1E; }
.cslmdb-theme-honneur .cslmdb-cert-recipient { color: #3D0B12; }
.cslmdb-theme-honneur .cslmdb-cert-recipient-rule { background: linear-gradient(90deg, transparent, #D4AF37, #58111A, #D4AF37, transparent); }
.cslmdb-theme-honneur .cslmdb-cert-qualite { color: #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-citation { color: #26181A; }
.cslmdb-theme-honneur .cslmdb-cert-qr-box { border: 1.5px solid #D4AF37; }
.cslmdb-theme-honneur .cslmdb-cert-ref { color: #58111A; }
.cslmdb-theme-honneur .cslmdb-cert-sign-line { background: #58111A; }

/* =========================================================
   4. DIPLÔME DE HAUTE DISTINCTION — Cadre Impérial Bleu Nuit & Or
   ========================================================= */
.cslmdb-theme-haute_distinction {
    background: #071428;
    color: #0B1D3A;
}
.cslmdb-theme-haute_distinction .cslmdb-cert-inner {
    padding: 18mm 23mm 16mm 23mm;
}
.cslmdb-theme-haute_distinction .cslmdb-cert-logo-wrap { border: 2px solid #D8B154; }
.cslmdb-theme-haute_distinction .cslmdb-cert-inst { color: #071428; }
.cslmdb-theme-haute_distinction .cslmdb-cert-motto { color: #8D6A1F; }
.cslmdb-theme-haute_distinction .cslmdb-cert-latin { color: #9A7422; font-weight: 700; }
.cslmdb-theme-haute_distinction .cslmdb-cert-title { color: #071428; font-size: 25.5pt; }
.cslmdb-theme-haute_distinction .cslmdb-cert-premise { color: #8D6A1F; }
.cslmdb-theme-haute_distinction .cslmdb-cert-recipient { color: #071428; }
.cslmdb-theme-haute_distinction .cslmdb-cert-recipient-rule { background: linear-gradient(90deg, transparent, #D8B154, #071428, #D8B154, transparent); }
.cslmdb-theme-haute_distinction .cslmdb-cert-qualite { color: #0F2D59; }
.cslmdb-theme-haute_distinction .cslmdb-cert-citation { color: #162235; }
.cslmdb-theme-haute_distinction .cslmdb-cert-qr-box { border: 1.5px solid #D8B154; }
.cslmdb-theme-haute_distinction .cslmdb-cert-ref { color: #0F2D59; }
.cslmdb-theme-haute_distinction .cslmdb-cert-sign-line { background: #071428; }

/* =========================================================
   5. DISTINCTION DE MEMBRE D'HONNEUR — Colonne Souveraine Anthracite & Or Champagne
   ========================================================= */
.cslmdb-theme-membre_honneur {
    background: #F7F4EC;
    color: #181C24;
}
.cslmdb-theme-membre_honneur .cslmdb-cert-inner {
    padding: 15mm 18mm 13mm 42mm;
}
.cslmdb-theme-membre_honneur .cslmdb-cert-logo-wrap { border: 2px solid #C9A24D; }
.cslmdb-theme-membre_honneur .cslmdb-cert-inst { color: #181C24; }
.cslmdb-theme-membre_honneur .cslmdb-cert-motto { color: #8C6D32; }
.cslmdb-theme-membre_honneur .cslmdb-cert-latin { color: #8C6D32; font-weight: 700; }
.cslmdb-theme-membre_honneur .cslmdb-cert-title { color: #181C24; font-size: 24pt; }
.cslmdb-theme-membre_honneur .cslmdb-cert-premise { color: #755823; }
.cslmdb-theme-membre_honneur .cslmdb-cert-recipient { color: #12151C; }
.cslmdb-theme-membre_honneur .cslmdb-cert-recipient-rule { background: linear-gradient(90deg, transparent, #C9A24D, #181C24, #C9A24D, transparent); }
.cslmdb-theme-membre_honneur .cslmdb-cert-qualite { color: #6E5322; }
.cslmdb-theme-membre_honneur .cslmdb-cert-citation { color: #222834; }
.cslmdb-theme-membre_honneur .cslmdb-cert-qr-box { border: 1.5px solid #C9A24D; }
.cslmdb-theme-membre_honneur .cslmdb-cert-ref { color: #6E5322; }
.cslmdb-theme-membre_honneur .cslmdb-cert-sign-line { background: #181C24; }
CSS;
    }
}

if (!function_exists('cslmdb_diplome_svg_decor')) {
    /**
     * Génère le décor vectoriel SVG spécifique à chacun des 5 modèles (bordures, guilloché, rosaces).
     */
    function cslmdb_diplome_svg_decor($type) {
        switch ($type) {
            case 'merite':
                return '
                <svg class="cslmdb-cert-svg-bg" viewBox="0 0 1122 794" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <linearGradient id="merGold" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#E5C87B"/>
                            <stop offset="50%" stop-color="#B68F40"/>
                            <stop offset="100%" stop-color="#876623"/>
                        </linearGradient>
                        <pattern id="merGuilloche" width="44" height="44" patternUnits="userSpaceOnUse">
                            <path d="M0,22 Q11,6 22,22 T44,22 M0,22 Q11,38 22,22 T44,22" fill="none" stroke="#123524" stroke-width="0.45" stroke-opacity="0.06"/>
                        </pattern>
                    </defs>
                    <rect x="0" y="0" width="1122" height="794" fill="url(#merGuilloche)"/>
                    <rect x="24" y="24" width="1074" height="746" fill="none" stroke="#123524" stroke-width="3.5"/>
                    <rect x="33" y="33" width="1056" height="728" fill="none" stroke="url(#merGold)" stroke-width="2"/>
                    <rect x="40" y="40" width="1042" height="714" fill="none" stroke="#123524" stroke-width="0.8" stroke-dasharray="6 4"/>
                    <!-- Rosaces d\'angle -->
                    <g stroke="url(#merGold)" stroke-width="1.6" fill="none">
                        <circle cx="48" cy="48" r="14"/><circle cx="48" cy="48" r="7" fill="#123524"/>
                        <circle cx="1074" cy="48" r="14"/><circle cx="1074" cy="48" r="7" fill="#123524"/>
                        <circle cx="48" cy="746" r="14"/><circle cx="48" cy="746" r="7" fill="#123524"/>
                        <circle cx="1074" cy="746" r="14"/><circle cx="1074" cy="746" r="7" fill="#123524"/>
                    </g>
                    <!-- Filigrane central discret -->
                    <circle cx="561" cy="410" r="145" fill="none" stroke="#C5A059" stroke-width="0.7" stroke-opacity="0.14"/>
                    <circle cx="561" cy="410" r="122" fill="none" stroke="#123524" stroke-width="0.5" stroke-opacity="0.08" stroke-dasharray="3 5"/>
                </svg>';

            case 'honneur':
                return '
                <svg class="cslmdb-cert-svg-bg" viewBox="0 0 1122 794" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <linearGradient id="honGold" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#F2D77E"/>
                            <stop offset="50%" stop-color="#C99E32"/>
                            <stop offset="100%" stop-color="#8A6414"/>
                        </linearGradient>
                        <pattern id="honMeander" width="28" height="28" patternUnits="userSpaceOnUse">
                            <path d="M0,14 H28 M14,0 V28" stroke="#58111A" stroke-width="0.35" stroke-opacity="0.045"/>
                            <circle cx="14" cy="14" r="5" fill="none" stroke="#C99E32" stroke-width="0.4" stroke-opacity="0.06"/>
                        </pattern>
                    </defs>
                    <rect x="0" y="0" width="1122" height="794" fill="url(#honMeander)"/>
                    <rect x="20" y="20" width="1082" height="754" fill="none" stroke="#58111A" stroke-width="6"/>
                    <rect x="30" y="30" width="1062" height="734" fill="none" stroke="url(#honGold)" stroke-width="2.2"/>
                    <rect x="38" y="38" width="1046" height="718" fill="none" stroke="#58111A" stroke-width="1"/>
                    <!-- Coins architecturaux -->
                    <path d="M20,76 L76,20 M1046,20 L1102,76 M20,718 L76,774 M1046,774 L1102,718" stroke="url(#honGold)" stroke-width="2.5"/>
                    <g fill="#58111A" stroke="url(#honGold)" stroke-width="1.5">
                        <polygon points="38,24 52,38 38,52 24,38"/>
                        <polygon points="1084,24 1098,38 1084,52 1070,38"/>
                        <polygon points="38,742 52,756 38,770 24,756"/>
                        <polygon points="1084,742 1098,756 1084,770 1070,756"/>
                    </g>
                    <circle cx="561" cy="405" r="165" fill="none" stroke="#58111A" stroke-width="0.6" stroke-opacity="0.08"/>
                </svg>';

            case 'haute_distinction':
                return '
                <svg class="cslmdb-cert-svg-bg" viewBox="0 0 1122 794" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <linearGradient id="hdGold" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#F7DF8D"/>
                            <stop offset="45%" stop-color="#D8B154"/>
                            <stop offset="100%" stop-color="#96701B"/>
                        </linearGradient>
                        <radialGradient id="hdParch" cx="50%" cy="48%" r="60%">
                            <stop offset="0%" stop-color="#FFFDF7"/>
                            <stop offset="100%" stop-color="#F6EFDF"/>
                        </radialGradient>
                        <pattern id="hdGuilloche" width="52" height="52" patternUnits="userSpaceOnUse">
                            <circle cx="26" cy="26" r="20" fill="none" stroke="#96701B" stroke-width="0.4" stroke-opacity="0.08"/>
                            <circle cx="26" cy="26" r="10" fill="none" stroke="#071428" stroke-width="0.35" stroke-opacity="0.05"/>
                        </pattern>
                    </defs>
                    <!-- Passe-partout Impérial Bleu Nuit -->
                    <rect x="0" y="0" width="1122" height="794" fill="#071428"/>
                    <rect x="16" y="16" width="1090" height="762" fill="none" stroke="url(#hdGold)" stroke-width="1.5" stroke-opacity="0.7"/>
                    <!-- Parchemin intérieur -->
                    <rect x="38" y="38" width="1046" height="718" fill="url(#hdParch)"/>
                    <rect x="38" y="38" width="1046" height="718" fill="url(#hdGuilloche)"/>
                    <rect x="38" y="38" width="1046" height="718" fill="none" stroke="url(#hdGold)" stroke-width="3.5"/>
                    <rect x="48" y="48" width="1026" height="698" fill="none" stroke="#071428" stroke-width="1"/>
                    <!-- Ornementations d\'angle -->
                    <g fill="url(#hdGold)">
                        <path d="M38,38 L92,38 L38,92 Z"/>
                        <path d="M1084,38 L1030,38 L1084,92 Z"/>
                        <path d="M38,756 L92,756 L38,702 Z"/>
                        <path d="M1084,756 L1030,756 L1084,702 Z"/>
                    </g>
                    <!-- Rosace d\'honneur centrale -->
                    <circle cx="561" cy="405" r="160" fill="none" stroke="url(#hdGold)" stroke-width="0.9" stroke-opacity="0.22"/>
                    <circle cx="561" cy="405" r="136" fill="none" stroke="#071428" stroke-width="0.6" stroke-opacity="0.1" stroke-dasharray="4 4"/>
                </svg>';

            case 'membre_honneur':
                return '
                <svg class="cslmdb-cert-svg-bg" viewBox="0 0 1122 794" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <linearGradient id="mhGold" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#F0D588"/>
                            <stop offset="50%" stop-color="#C9A24D"/>
                            <stop offset="100%" stop-color="#876623"/>
                        </linearGradient>
                        <pattern id="mhGrid" width="36" height="36" patternUnits="userSpaceOnUse">
                            <path d="M18,0 L36,18 L18,36 L0,18 Z" fill="none" stroke="#C9A24D" stroke-width="0.35" stroke-opacity="0.09"/>
                        </pattern>
                    </defs>
                    <rect x="0" y="0" width="1122" height="794" fill="#F7F4EC"/>
                    <rect x="115" y="0" width="1007" height="794" fill="url(#mhGrid)"/>
                    <!-- Colonne cérémonielle gauche -->
                    <rect x="0" y="0" width="118" height="794" fill="#141820"/>
                    <rect x="118" y="0" width="6" height="794" fill="url(#mhGold)"/>
                    <line x1="18" y1="24" x2="18" y2="770" stroke="url(#mhGold)" stroke-width="1" stroke-opacity="0.6"/>
                    <g fill="none" stroke="url(#mhGold)" stroke-width="1.3">
                        <polygon points="59,90 83,114 59,138 35,114"/>
                        <circle cx="59" cy="114" r="6" fill="url(#mhGold)"/>
                        <polygon points="59,656 83,680 59,704 35,680"/>
                        <circle cx="59" cy="680" r="6" fill="url(#mhGold)"/>
                    </g>
                    <text x="59" y="400" fill="#D8B96E" font-family="Cinzel, serif" font-size="11" letter-spacing="6" text-anchor="middle" transform="rotate(-90 59 400)">MEMBRE D&#39;HONNEUR • CSLMDB</text>
                    <!-- Cadre droit -->
                    <rect x="136" y="22" width="962" height="750" fill="none" stroke="#181C24" stroke-width="1.8"/>
                    <rect x="143" y="29" width="948" height="736" fill="none" stroke="url(#mhGold)" stroke-width="1.1"/>
                </svg>';

            case 'participation':
            default:
                return '
                <svg class="cslmdb-cert-svg-bg" viewBox="0 0 1122 794" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <pattern id="partLines" width="48" height="48" patternUnits="userSpaceOnUse">
                            <path d="M0,24 Q24,8 48,24 T96,24" fill="none" stroke="#0B1D3A" stroke-width="0.35" stroke-opacity="0.045"/>
                        </pattern>
                    </defs>
                    <rect x="0" y="0" width="1122" height="794" fill="url(#partLines)"/>
                    <rect x="24" y="24" width="1074" height="746" fill="none" stroke="#0B1D3A" stroke-width="2.5"/>
                    <rect x="32" y="32" width="1058" height="730" fill="none" stroke="#B8964A" stroke-width="1.1"/>
                    <!-- Équerres géométriques -->
                    <g stroke="#1D6F8A" stroke-width="2.2" fill="none">
                        <polyline points="24,62 24,24 62,24"/>
                        <polyline points="1060,24 1098,24 1098,62"/>
                        <polyline points="24,732 24,770 62,770"/>
                        <polyline points="1060,770 1098,770 1098,732"/>
                    </g>
                    <circle cx="561" cy="405" r="130" fill="none" stroke="#B8964A" stroke-width="0.6" stroke-opacity="0.12"/>
                </svg>';
        }
    }
}

if (!function_exists('cslmdb_diplome_svg_sceau')) {
    /**
     * Génère le sceau médaillon institutionnel adapté au niveau de distinction.
     */
    function cslmdb_diplome_svg_sceau($type, $code) {
        $palettes = [
            'participation'     => ['ring' => '#0B1D3A', 'gold' => '#B8964A', 'ribbon' => '#1D6F8A', 'label' => 'CERTIFIÉ'],
            'merite'            => ['ring' => '#123524', 'gold' => '#C5A059', 'ribbon' => '#123524', 'label' => 'MÉRITE'],
            'honneur'           => ['ring' => '#58111A', 'gold' => '#D4AF37', 'ribbon' => '#58111A', 'label' => 'HONNEUR'],
            'haute_distinction' => ['ring' => '#071428', 'gold' => '#E2BE67', 'ribbon' => '#071428', 'label' => 'EXCELLENCE'],
            'membre_honneur'    => ['ring' => '#141820', 'gold' => '#D8B96E', 'ribbon' => '#141820', 'label' => 'HONORIS'],
        ];
        $p = $palettes[$type] ?? $palettes['participation'];
        $safeLabel = htmlspecialchars($p['label'], ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars((string) $code, ENT_QUOTES, 'UTF-8');

        return '
        <svg width="92" height="106" viewBox="0 0 92 106" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <defs>
                <radialGradient id="sealG_' . $type . '" cx="35%" cy="30%" r="70%">
                    <stop offset="0%" stop-color="#FFF2B8"/>
                    <stop offset="55%" stop-color="' . $p['gold'] . '"/>
                    <stop offset="100%" stop-color="#7B5A18"/>
                </radialGradient>
            </defs>
            <!-- Rubans -->
            <polygon points="30,66 44,66 39,102 31,94 23,102" fill="' . $p['ribbon'] . '" stroke="' . $p['gold'] . '" stroke-width="0.8"/>
            <polygon points="48,66 62,66 69,102 61,94 53,102" fill="' . $p['ribbon'] . '" stroke="' . $p['gold'] . '" stroke-width="0.8"/>
            <!-- Médaillon -->
            <circle cx="46" cy="42" r="34" fill="url(#sealG_' . $type . ')" stroke="' . $p['ring'] . '" stroke-width="2"/>
            <circle cx="46" cy="42" r="28" fill="' . $p['ring'] . '" stroke="' . $p['gold'] . '" stroke-width="1.2" stroke-dasharray="2 2"/>
            <circle cx="46" cy="42" r="22" fill="none" stroke="' . $p['gold'] . '" stroke-width="0.8"/>
            <text x="46" y="37" fill="#FFFFFF" font-family="Cinzel, serif" font-size="6.4" font-weight="700" letter-spacing="1.2" text-anchor="middle">CSLMDB</text>
            <text x="46" y="47" fill="' . $p['gold'] . '" font-family="Cinzel, serif" font-size="6.6" font-weight="700" letter-spacing="0.8" text-anchor="middle">' . $safeLabel . '</text>
            <text x="46" y="56" fill="#E2E8F0" font-family="Space Mono, monospace" font-size="5.2" text-anchor="middle">' . $safeCode . '</text>
        </svg>';
    }
}

if (!function_exists('cslmdb_diplome_svg_cachet')) {
    /**
     * Cachet officiel du Club Scientifique du Lycée Maba Diakhou Ba.
     */
    function cslmdb_diplome_svg_cachet($type) {
        $color = '#0B1D3A';
        if ($type === 'merite') $color = '#123524';
        elseif ($type === 'honneur') $color = '#58111A';
        elseif ($type === 'membre_honneur') $color = '#181C24';

        return '
        <svg class="cslmdb-cert-cachet-overlay" width="84" height="84" viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <circle cx="50" cy="50" r="45" fill="none" stroke="' . $color . '" stroke-width="2" stroke-dasharray="3 1.5"/>
            <circle cx="50" cy="50" r="39" fill="none" stroke="' . $color . '" stroke-width="1"/>
            <circle cx="50" cy="50" r="24" fill="none" stroke="' . $color . '" stroke-width="1"/>
            <text x="50" y="21" fill="' . $color . '" font-family="Cinzel, serif" font-size="6.2" font-weight="700" text-anchor="middle" letter-spacing="0.8">CLUB SCIENTIFIQUE</text>
            <text x="50" y="48" fill="' . $color . '" font-family="Cinzel, serif" font-size="8.5" font-weight="800" text-anchor="middle">CSLMDB</text>
            <text x="50" y="58" fill="' . $color . '" font-family="EB Garamond, serif" font-size="5.6" font-weight="600" text-anchor="middle">NIORO DU RIP</text>
            <text x="50" y="84" fill="' . $color . '" font-family="Cinzel, serif" font-size="5.5" font-weight="700" text-anchor="middle" letter-spacing="0.5">LYCÉE MABA DIAKHOU BA</text>
        </svg>';
    }
}

if (!function_exists('cslmdb_render_diplome_sheet')) {
    /**
     * Génère le HTML complet d'une planche A4 Paysage pour une distinction donnée.
     *
     * @param array $doc   Enregistrement `alumni_distinctions` joint avec `alumni_profiles`
     * @param array $opts  Options ('logo_src', 'qr_id', 'verify_url')
     */
    function cslmdb_render_diplome_sheet(array $doc, array $opts = []) {
        $catalogue = cslmdb_catalogue_distinctions();
        $type = (string) ($doc['type_diplome'] ?? 'participation');
        if (!isset($catalogue[$type])) {
            $type = 'participation';
        }
        $meta = $catalogue[$type];

        $nomComplet = trim((string) ($doc['nom_complet'] ?? (($doc['prenom'] ?? '') . ' ' . ($doc['nom'] ?? ''))));
        if ($nomComplet === '') {
            $nomComplet = 'Récipiendaire CSLMDB';
        }

        $periode = trim((string) ($doc['periode_ou_promo'] ?? ''));
        if ($periode === '') {
            $periode = cslmdb_formater_periode_alumni($doc);
        }

        $ancienneFonction = trim((string) ($doc['ancienne_fonction'] ?? ''));
        $qualiteLigne = ($ancienneFonction !== '')
            ? ($ancienneFonction . ' • ' . $periode)
            : $periode;

        $citation = cslmdb_texte_distinction($type, $nomComplet, $doc, $doc['motif_personnalise'] ?? '');

        $dateBrute = trim((string) ($doc['date_delivrance'] ?? date('Y-m-d')));
        $ts = strtotime($dateBrute) ?: time();
        $moisFr = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $dateFormatee = date('d', $ts) . ' ' . ($moisFr[(int) date('n', $ts)] ?? date('m', $ts)) . ' ' . date('Y', $ts);

        $sigNom = trim((string) ($doc['signataire_nom'] ?? 'Le Président du CSLMDB'));
        if ($sigNom === '') $sigNom = 'Le Président du CSLMDB';
        $sigFonc = trim((string) ($doc['signataire_fonction'] ?? 'Club Scientifique du Lycée Maba Diakhou Ba'));
        if ($sigFonc === '') $sigFonc = 'Club Scientifique du Lycée Maba Diakhou Ba';

        $ref = trim((string) ($doc['reference_numero'] ?? 'CSLMDB-APERCU-2026'));
        $logoSrc = $opts['logo_src'] ?? '/assets/logo-cslmdb.png';
        $qrId = $opts['qr_id'] ?? ('qr_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $ref));
        $verifyUrl = $opts['verify_url'] ?? ('https://cslmdb.vercel.app/diplome.php?ref=' . urlencode($ref));

        $safeLogo = htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8');
        $safeLatin = htmlspecialchars($meta['mention_lat'], ENT_QUOTES, 'UTF-8');
        $safeTitre = htmlspecialchars($meta['titre'], ENT_QUOTES, 'UTF-8');
        $safeNom = htmlspecialchars(html_entity_decode($nomComplet, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $safeQualite = htmlspecialchars(html_entity_decode($qualiteLigne, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $safeCitation = nl2br(htmlspecialchars(html_entity_decode($citation, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'));
        $safeDate = htmlspecialchars($dateFormatee, ENT_QUOTES, 'UTF-8');
        $safeRef = htmlspecialchars($ref, ENT_QUOTES, 'UTF-8');
        $safeSigNom = htmlspecialchars($sigNom, ENT_QUOTES, 'UTF-8');
        $safeSigFonc = htmlspecialchars($sigFonc, ENT_QUOTES, 'UTF-8');
        $safeQrId = htmlspecialchars($qrId, ENT_QUOTES, 'UTF-8');
        $safeVerify = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

        $svgDecor = cslmdb_diplome_svg_decor($type);
        $svgSceau = cslmdb_diplome_svg_sceau($type, $meta['code']);
        $svgCachet = cslmdb_diplome_svg_cachet($type);

        $orHex = htmlspecialchars($meta['or_hex'], ENT_QUOTES, 'UTF-8');

        return <<<HTML
<div class="cslmdb-cert-sheet cslmdb-theme-{$type}" data-ref="{$safeRef}" data-type="{$type}">
    {$svgDecor}
    <div class="cslmdb-cert-inner">
        <div class="cslmdb-cert-header">
            <div class="cslmdb-cert-brand">
                <div class="cslmdb-cert-logo-wrap">
                    <img src="{$safeLogo}" alt="Logo CSLMDB" crossorigin="anonymous">
                </div>
                <div>
                    <div class="cslmdb-cert-inst">Club Scientifique du Lycée Maba Diakhou Ba</div>
                    <div class="cslmdb-cert-subinst">Nioro du Rip • République du Sénégal • Réseau Alumni</div>
                </div>
            </div>
            <div class="cslmdb-cert-motto">
                Observer • Imaginer<br>Construire • Partager
            </div>
        </div>

        <div class="cslmdb-cert-body">
            <div class="cslmdb-cert-latin">{$safeLatin}</div>
            <h1 class="cslmdb-cert-title">{$safeTitre}</h1>
            <div class="cslmdb-cert-divider">
                <svg width="180" height="12" viewBox="0 0 180 12" xmlns="http://www.w3.org/2000/svg">
                    <line x1="0" y1="6" x2="72" y2="6" stroke="{$orHex}" stroke-width="1"/>
                    <polygon points="90,1 96,6 90,11 84,6" fill="{$orHex}"/>
                    <line x1="108" y1="6" x2="180" y2="6" stroke="{$orHex}" stroke-width="1"/>
                </svg>
            </div>
            <div class="cslmdb-cert-premise">Décerné officiellement à</div>
            <div class="cslmdb-cert-recipient">{$safeNom}</div>
            <div class="cslmdb-cert-recipient-rule"></div>
            <div class="cslmdb-cert-qualite">{$safeQualite}</div>
            <p class="cslmdb-cert-citation">{$safeCitation}</p>
        </div>

        <div class="cslmdb-cert-footer">
            <div class="cslmdb-cert-meta-left">
                <div class="cslmdb-cert-qr-box" id="{$safeQrId}" data-qr-url="{$safeVerify}" title="Vérification officielle"></div>
                <div class="cslmdb-cert-meta-lines">
                    <div><strong>Fait à Nioro du Rip</strong>, le {$safeDate}</div>
                    <div>Période : {$safeQualite}</div>
                    <div class="cslmdb-cert-ref">Réf. {$safeRef}</div>
                </div>
            </div>

            <div class="cslmdb-cert-seal-wrap">
                {$svgSceau}
            </div>

            <div class="cslmdb-cert-sign-right">
                {$svgCachet}
                <div class="cslmdb-cert-sign-line"></div>
                <div class="cslmdb-cert-sign-name">{$safeSigNom}</div>
                <div class="cslmdb-cert-sign-role">{$safeSigFonc}</div>
            </div>
        </div>
    </div>
</div>
HTML;
    }
}
