<?php
/**
 * Sitemap XML dynamique du CSLMDB — Science & Innovation Ecosystem.
 * Servi sur /sitemap.xml via api/index.php.
 */

require_once __DIR__ . '/includes/db.php';

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');

$base = 'https://cslmdb.vercel.app';

$pages = [
    ['loc' => '/',                   'changefreq' => 'daily',   'priority' => '1.0'],
    ['loc' => '/a-propos.php',       'changefreq' => 'monthly', 'priority' => '0.8'],
    ['loc' => '/projets.php',        'changefreq' => 'weekly',  'priority' => '0.9'],
    ['loc' => '/academy.php',        'changefreq' => 'weekly',  'priority' => '0.9'],
    ['loc' => '/challenges.php',     'changefreq' => 'weekly',  'priority' => '0.8'],
    ['loc' => '/agenda.php',         'changefreq' => 'weekly',  'priority' => '0.8'],
    ['loc' => '/alumni.php',         'changefreq' => 'weekly',  'priority' => '0.8'],
    ['loc' => '/organisation.php',   'changefreq' => 'monthly', 'priority' => '0.7'],
    ['loc' => '/palmares.php',       'changefreq' => 'monthly', 'priority' => '0.8'],
    ['loc' => '/media.php',          'changefreq' => 'weekly',  'priority' => '0.7'],
    ['loc' => '/bibliotheque.php',   'changefreq' => 'weekly',  'priority' => '0.7'],
    ['loc' => '/partenaires.php',    'changefreq' => 'monthly', 'priority' => '0.7'],
    ['loc' => '/informations.php',   'changefreq' => 'weekly',  'priority' => '0.8'],
    ['loc' => '/galerie.php',        'changefreq' => 'weekly',  'priority' => '0.7'],
    ['loc' => '/forum.php',          'changefreq' => 'daily',   'priority' => '0.7'],
    ['loc' => '/devenir-membre.php', 'changefreq' => 'monthly', 'priority' => '0.9'],
    ['loc' => '/contact.php',        'changefreq' => 'monthly', 'priority' => '0.6'],
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

$today = date('Y-m-d');
foreach ($pages as $p) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars($base . $p['loc'], ENT_XML1, 'UTF-8') . "</loc>\n";
    echo "    <lastmod>{$today}</lastmod>\n";
    echo "    <changefreq>{$p['changefreq']}</changefreq>\n";
    echo "    <priority>{$p['priority']}</priority>\n";
    echo "  </url>\n";
}

// Ajouter les actualités publiées
if (isset($mysqli) && $mysqli instanceof mysqli) {
    try {
        if ($resInfo = $mysqli->query("SELECT id, date_publication FROM informations ORDER BY id DESC LIMIT 100")) {
            while ($row = $resInfo->fetch_assoc()) {
                $lastmod = !empty($row['date_publication']) ? date('Y-m-d', strtotime($row['date_publication'])) : $today;
                echo "  <url>\n";
                echo "    <loc>" . htmlspecialchars($base . '/informations.php?id=' . (int) $row['id'], ENT_XML1, 'UTF-8') . "</loc>\n";
                echo "    <lastmod>{$lastmod}</lastmod>\n";
                echo "    <changefreq>monthly</changefreq>\n";
                echo "    <priority>0.6</priority>\n";
                echo "  </url>\n";
            }
        }
        if ($resProj = $mysqli->query("SELECT id, updated_at, created_at FROM projets WHERE statut_validation = 'valide' ORDER BY id DESC LIMIT 100")) {
            while ($row = $resProj->fetch_assoc()) {
                $dt = $row['updated_at'] ?: ($row['created_at'] ?? '');
                $lastmod = $dt ? date('Y-m-d', strtotime($dt)) : $today;
                echo "  <url>\n";
                echo "    <loc>" . htmlspecialchars($base . '/projets.php?id=' . (int) $row['id'], ENT_XML1, 'UTF-8') . "</loc>\n";
                echo "    <lastmod>{$lastmod}</lastmod>\n";
                echo "    <changefreq>weekly</changefreq>\n";
                echo "    <priority>0.7</priority>\n";
                echo "  </url>\n";
            }
        }
    } catch (Throwable $e) {
        // Ignorer si schéma non encore initialisé
    }
}

echo "</urlset>\n";
