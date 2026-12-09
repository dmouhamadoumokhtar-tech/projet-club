<?php
/**
 * Module d'e-mails d'accusé de réception d'inscription — CSLMDB.
 * Envoie les instructions de règlement des frais (500 F CFA) et d'accès à la carte
 * officielle après validation administrative.
 */

require_once __DIR__ . '/config_mail.php';
require_once __DIR__ . '/SMTPMailer.php';

if (!function_exists('cslmdb_assurer_colonne_mail_inscription')) {
    /**
     * Ajoute la colonne `mail_inscription_envoye_at` à `membres` si absente.
     */
    function cslmdb_assurer_colonne_mail_inscription($mysqli) {
        static $done = false;
        if ($done || !($mysqli instanceof mysqli)) {
            return;
        }
        try {
            $res = $mysqli->query("
                SELECT COUNT(*) AS nb
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'membres'
                  AND COLUMN_NAME = 'mail_inscription_envoye_at'
            ");
            $row = $res ? $res->fetch_assoc() : null;
            if ((int) ($row['nb'] ?? 0) === 0) {
                $mysqli->query("ALTER TABLE membres ADD COLUMN mail_inscription_envoye_at DATETIME NULL DEFAULT NULL");
            }
            $done = true;
        } catch (Throwable $e) {
            error_log('CSLMDB ensure mail_inscription_envoye_at warning: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cslmdb_construire_mail_inscription_recue')) {
    /**
     * Construit le sujet et le contenu HTML de l'e-mail d'accusé de réception d'inscription.
     */
    function cslmdb_construire_mail_inscription_recue($prenom, $nom, $email = '', $telephone = '', $profile_type = 'eleve') {
        $prenomClean = trim((string) $prenom);
        $nomClean = trim((string) $nom);
        $nomComplet = trim($prenomClean . ' ' . $nomClean);
        if ($nomComplet === '') {
            $nomComplet = 'candidat(e)';
        }

        if (function_exists('cslmdb_frais_inscription_par_profil')) {
            $fraisInfo = cslmdb_frais_inscription_par_profil($profile_type);
        } else {
            $pt = strtolower(trim((string) ($profile_type ?? 'eleve')));
            $fraisInfo = ($pt === 'professeur' || $pt === 'autre')
                ? ['montant' => 5000, 'libelle' => '5 000 F CFA', 'profil' => ($pt === 'professeur' ? 'Professeur' : 'Autre membre')]
                : ['montant' => 500, 'libelle' => '500 F CFA', 'profil' => 'Élève'];
        }

        $safeNomComplet = htmlspecialchars(html_entity_decode($nomComplet, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $safeFrais = htmlspecialchars($fraisInfo['libelle'], ENT_QUOTES, 'UTF-8');
        $safeProfil = htmlspecialchars($fraisInfo['profil'], ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars(trim((string) $email), ENT_QUOTES, 'UTF-8');
        $safeTel = htmlspecialchars(trim((string) $telephone), ENT_QUOTES, 'UTF-8');

        $baseUrl = function_exists('cslmdb_base_url') ? cslmdb_base_url() : 'https://cslmdb.vercel.app';
        $connexionUrl = rtrim($baseUrl, '/') . '/connexion.php';
        $safeConnexionUrl = htmlspecialchars($connexionUrl, ENT_QUOTES, 'UTF-8');

        $subject = "Inscription reçue — Règlement des frais et validation | CSLMDB";

        $identifiantsHtml = '';
        if ($safeEmail !== '' || $safeTel !== '') {
            $lignesId = [];
            if ($safeEmail !== '') {
                $lignesId[] = "<strong>E-mail :</strong> " . $safeEmail;
            }
            if ($safeTel !== '') {
                $lignesId[] = "<strong>Téléphone :</strong> " . $safeTel;
            }
            $identifiantsHtml = "
                <div style=\"background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:12px 14px;margin:16px 0;font-size:14px;color:#334155;\">
                    <div style=\"font-weight:700;color:#0a192f;margin-bottom:6px;\">Vos identifiants de connexion :</div>
                    " . implode('<br>', $lignesId) . "
                    <div style=\"margin-top:6px;font-size:12px;color:#64748b;\">Utilisez votre mot de passe choisi lors de l'inscription pour vous connecter.</div>
                </div>
            ";
        }

        $html = "<!DOCTYPE html>
<html lang=\"fr\">
<head>
<meta charset=\"UTF-8\">
<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
<title>" . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . "</title>
</head>
<body style=\"margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;\">
  <table role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"background-color:#f1f5f9;padding:24px 12px;\">
    <tr>
      <td align=\"center\">
        <table role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"max-width:600px;background-color:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 18px rgba(10,25,47,0.08);\">
          <tr>
            <td style=\"background-color:#0a192f;padding:24px 28px;border-bottom:4px solid #64ffda;\">
              <div style=\"font-size:12px;letter-spacing:1.2px;text-transform:uppercase;color:#64ffda;font-weight:700;\">CSLMDB — Science &amp; Innovation Ecosystem</div>
              <h1 style=\"margin:6px 0 0;font-size:20px;line-height:1.35;color:#ffffff;\">Demande d'inscription bien reçue</h1>
            </td>
          </tr>
          <tr>
            <td style=\"padding:26px 28px;font-size:15px;line-height:1.65;color:#1e293b;\">
              <p style=\"margin-top:0;\">Bonjour <strong>{$safeNomComplet}</strong>,</p>
              <p>Nous avons bien reçu votre demande d'inscription au <strong>Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)</strong>.</p>

              <div style=\"background-color:#eff6ff;border-left:4px solid #0d6efd;border-radius:6px;padding:14px 16px;margin:18px 0;\">
                <div style=\"font-weight:700;color:#0a192f;margin-bottom:6px;\">Étape suivante : règlement des frais d'adhésion</div>
                <p style=\"margin:0 0 8px;\">Votre dossier est actuellement <strong>en attente de validation par l'administration</strong>. Pour que votre inscription soit acceptée, merci de régler les frais d'inscription de <strong>{$safeFrais}</strong> (profil {$safeProfil}) auprès du trésorier du club :</p>
                <div style=\"font-weight:700;color:#0d6efd;\">Contacts Trésorerie : 75 642 91 13 / 78 244 01 70</div>
              </div>

              <p>Dès que le paiement aura été confirmé et que l'administrateur aura validé votre inscription, votre <strong>carte officielle numérique de membre (avec QR code)</strong> sera générée automatiquement. Vous pourrez la consulter et la télécharger à tout moment en vous connectant avec vos identifiants.</p>

              {$identifiantsHtml}

              <div style=\"text-align:center;margin:24px 0 10px;\">
                <a href=\"{$safeConnexionUrl}\" style=\"display:inline-block;background-color:#0d6efd;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:8px;font-size:15px;\">Accéder à mon espace / Me connecter</a>
              </div>
            </td>
          </tr>
          <tr>
            <td style=\"background-color:#0a192f;padding:16px 28px;text-align:center;color:#94a3b8;font-size:12px;\">
              <div style=\"color:#64ffda;font-weight:600;margin-bottom:4px;\">Observer. Imaginer. Construire. Partager.</div>
              <div>Club Scientifique du Lycée Maba Diakhou Ba (Nioro du Rip) — Message automatique</div>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>";

        return [
            'subject' => $subject,
            'html'    => $html,
        ];
    }
}

if (!function_exists('cslmdb_envoyer_mail_inscription_recue')) {
    /**
     * Envoie l'e-mail d'accusé de réception à un membre et horodate l'envoi en base si réussi.
     * Retourne ['ok' => bool, 'error' => string].
     */
    function cslmdb_envoyer_mail_inscription_recue(array $membre, $mysqli = null) {
        $email = trim((string) ($membre['email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Adresse e-mail absente ou invalide.'];
        }

        try {
            $contenu = cslmdb_construire_mail_inscription_recue(
                $membre['prenom'] ?? '',
                $membre['nom'] ?? '',
                $email,
                $membre['telephone'] ?? '',
                $membre['profile_type'] ?? 'eleve'
            );

            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $ok = $mailer->send($email, $contenu['subject'], $contenu['html'], [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);

            if ($ok) {
                $mid = (int) ($membre['id'] ?? 0);
                if ($mysqli instanceof mysqli && $mid > 0) {
                    try {
                        cslmdb_assurer_colonne_mail_inscription($mysqli);
                        $st = $mysqli->prepare("UPDATE membres SET mail_inscription_envoye_at = NOW() WHERE id = ?");
                        if ($st) {
                            $st->bind_param("i", $mid);
                            $st->execute();
                            $st->close();
                        }
                    } catch (Throwable $dbErr) {
                        error_log('CSLMDB update mail_inscription_envoye_at warning: ' . $dbErr->getMessage());
                    }
                }
                return ['ok' => true, 'error' => ''];
            }

            return ['ok' => false, 'error' => $mailer->getLastError() ?: 'Échec d\'envoi SMTP.'];
        } catch (Throwable $e) {
            error_log('CSLMDB mail_inscription_recue error: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('cslmdb_envoyer_lot_mail_inscription_recue')) {
    /**
     * Envoie en lot personnalisé l'e-mail d'accusé de réception aux membres en attente.
     * Retourne ['sent' => int, 'failed' => int, 'sent_ids' => array, 'error' => string].
     */
    function cslmdb_envoyer_lot_mail_inscription_recue($mysqli, array $membres) {
        if ($mysqli instanceof mysqli) {
            cslmdb_assurer_colonne_mail_inscription($mysqli);
        }

        $items = [];
        foreach ($membres as $m) {
            $email = trim((string) ($m['email'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $contenu = cslmdb_construire_mail_inscription_recue(
                $m['prenom'] ?? '',
                $m['nom'] ?? '',
                $email,
                $m['telephone'] ?? '',
                $m['profile_type'] ?? 'eleve'
            );
            $items[] = [
                'id'      => (int) ($m['id'] ?? 0),
                'to'      => $email,
                'subject' => $contenu['subject'],
                'message' => $contenu['html'],
            ];
        }

        if (empty($items)) {
            return ['sent' => 0, 'failed' => 0, 'sent_ids' => [], 'error' => 'Aucun membre éligible avec adresse e-mail valide.'];
        }

        try {
            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $res = $mailer->sendPersonalizedBatch($items, [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);

            if (!empty($res['sent_ids']) && $mysqli instanceof mysqli) {
                $st = $mysqli->prepare("UPDATE membres SET mail_inscription_envoye_at = NOW() WHERE id = ?");
                if ($st) {
                    foreach ($res['sent_ids'] as $sid) {
                        $mid = (int) $sid;
                        if ($mid > 0) {
                            $st->bind_param("i", $mid);
                            $st->execute();
                        }
                    }
                    $st->close();
                }
            }

            return $res;
        } catch (Throwable $e) {
            error_log('CSLMDB mail_inscription_lot error: ' . $e->getMessage());
            return ['sent' => 0, 'failed' => count($items), 'sent_ids' => [], 'error' => $e->getMessage()];
        }
    }
}
