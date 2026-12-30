<?php
require_once __DIR__ . '/config_mail.php';
$footer_prefixe = (strpos((string) ($_SERVER['PHP_SELF'] ?? ''), 'admin/') !== false) ? '../' : '';
?>
    </main>
    <footer class="bg-dark text-white py-4 mt-auto">
        <div class="container">
            <div class="row">
                <div class="col-md-4 mb-3">
                    <h5>CSLMDB Ecosystem</h5>
                    <p class="text-muted mb-1">Observer. Imaginer. Construire. Partager.</p>
                    <p class="text-muted small mb-0">Lycée Maba Diakhou Ba — Nioro du Rip, Sénégal</p>
                </div>
                <div class="col-md-4 mb-3">
                    <h5>Navigation</h5>
                    <div class="row">
                        <div class="col-6">
                            <ul class="list-unstyled small mb-0">
                                <li><a href="<?php echo $footer_prefixe; ?>a-propos.php" class="text-muted text-decoration-none">À propos &amp; Vision du club</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>annuaire.php" class="text-muted text-decoration-none">Annuaire des membres</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>alumni.php" class="text-muted text-decoration-none">Nos Alumni &amp; Histoire</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>organisation.php" class="text-muted text-decoration-none">Organisation &amp; Commissions</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>projets.php" class="text-muted text-decoration-none">Innovation Lab</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>palmares.php" class="text-muted text-decoration-none">Palmarès &amp; Distinctions</a></li>
                            </ul>
                        </div>
                        <div class="col-6">
                            <ul class="list-unstyled small mb-0">
                                <li><a href="<?php echo $footer_prefixe; ?>academy.php" class="text-muted text-decoration-none">CSLMDB Academy</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>challenges.php" class="text-muted text-decoration-none">Challenges &amp; Quiz</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>agenda.php" class="text-muted text-decoration-none">Agenda &amp; Événements</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>forum.php" class="text-muted text-decoration-none">Forum scientifique</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>bibliotheque.php" class="text-muted text-decoration-none">Bibliothèque</a></li>
                                <li><a href="<?php echo $footer_prefixe; ?>partenaires.php" class="text-muted text-decoration-none">Réseau &amp; Partenaires</a></li>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <h5>Contact</h5>
                    <p class="mb-2">
                        <i class="fas fa-envelope me-2"></i>
                        <a href="mailto:<?php echo htmlspecialchars(CLUB_CONTACT_EMAIL, ENT_QUOTES, 'UTF-8'); ?>" class="text-white text-decoration-none" style="word-break: break-all;">
                            <?php echo htmlspecialchars(CLUB_CONTACT_EMAIL, ENT_QUOTES, 'UTF-8'); ?>
                        </a>
                    </p>
                    <p class="mb-0">
                        <i class="fas fa-phone me-2"></i>
                        <a href="tel:+221775889711" class="text-white text-decoration-none">+221 77 588 97 11</a>
                    </p>
                </div>
            </div>
            <hr>
            <div class="text-center">
                <p class="mb-0">&copy; <?php echo date('Y'); ?> CSLMDB - Tous droits réservés</p>
            </div>
        </div>
    </footer>

    <!-- Boutons flottants Réseaux (Facebook & WhatsApp) -->
    <div class="social-floating-dock no-print" aria-label="Réseaux sociaux CSLMDB">
        <a href="https://www.facebook.com/profile.php?id=61564559681243" class="facebook-btn" target="_blank" rel="noopener noreferrer" title="Suivre le CSLMDB sur Facebook" aria-label="Page Facebook CSLMDB">
            <i class="fab fa-facebook-f"></i>
        </a>
        <a href="https://chat.whatsapp.com/BSFSXUpOibU4TiYzw2WKTN" class="whatsapp-btn" target="_blank" rel="noopener noreferrer" title="Rejoindre le groupe WhatsApp" aria-label="Groupe WhatsApp CSLMDB">
            <div class="whatsapp-pulse"></div>
            <i class="fab fa-whatsapp"></i>
        </a>
    </div>

    <!-- Bootstrap Bundle with Popper -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Script JavaScript principal -->
    <script src="<?php echo $footer_prefixe; ?>js/script.js"></script>

    <?php
    if (!empty($scripts_supplementaires)) {
        echo $scripts_supplementaires;
    } elseif (basename((string) ($_SERVER['PHP_SELF'] ?? '')) === 'devenir-membre.php') {
        echo '<script src="js/validation.js"></script>';
    }
    ?>

</body>
</html>
