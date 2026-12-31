/**
 * CSLMDB — Composant interactif de Carte de Membre + Rendu HD 300 DPI + Export PNG & PDF natif
 *
 * - Utilise exclusivement le logo officiel `assets/logo-cslmdb.png`
 * - Utilise la vraie photo du membre ou l'avatar neutre `assets/default-avatar.svg`
 * - Génère des QR codes haute netteté via `CSLMDBQr` (sans dépendance externe)
 * - Exporte en PNG haute définition (Recto + Verso) et en PDF 1.4 imprimable à l'échelle ISO ID-1 (85.6mm x 53.98mm)
 */
(function (global) {
    'use strict';

    const CARD_W = 1011; // 85.6 mm à 300 DPI
    const CARD_H = 638;  // 53.98 mm à 300 DPI

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function normalizeProfileType(raw) {
        const val = String(raw || '').trim().toLowerCase();
        if (val === 'professeur' || val === 'autre') {
            return val;
        }
        return 'eleve';
    }

    function statusMeta(code) {
        switch (code) {
            case 'ACTIF':
                return { cls: 'status-active', bg: 'rgba(16,185,129,0.22)', border: '#34d399', color: '#6ee7b7', label: 'ACTIF' };
            case 'SUSPENDU':
                return { cls: 'status-suspended', bg: 'rgba(239,68,68,0.24)', border: '#f87171', color: '#fca5a5', label: 'SUSPENDU' };
            case 'EXPIRE':
                return { cls: 'status-expired', bg: 'rgba(148,163,184,0.24)', border: '#94a3b8', color: '#cbd5e1', label: 'EXPIRÉ' };
            default:
                return { cls: 'status-pending', bg: 'rgba(245,158,11,0.22)', border: '#fbbf24', color: '#fcd34d', label: 'EN ATTENTE' };
        }
    }

    /**
     * Charge une image de manière asynchrone pour le rendu Canvas HD.
     */
    function loadImage(src) {
        return new Promise((resolve) => {
            if (!src) {
                resolve(null);
                return;
            }
            const img = new Image();
            img.onload = () => resolve(img);
            img.onerror = () => resolve(null);
            img.src = src;
        });
    }

    function loadImageAsBlob(src) {
        return fetch(src, { credentials: 'same-origin', cache: 'no-store' })
            .then((response) => {
                if (!response.ok || !response.headers.get('content-type')?.startsWith('image/')) {
                    throw new Error('Photo proxy did not return an image.');
                }
                if (/assets\/default-avatar\.svg(?:$|\?)/i.test(response.url)) {
                    throw new Error('Photo proxy returned the default avatar.');
                }
                return response.blob();
            })
            .then((blob) => new Promise((resolve, reject) => {
                const objectUrl = URL.createObjectURL(blob);
                const img = new Image();
                img.onload = () => {
                    URL.revokeObjectURL(objectUrl);
                    resolve(img);
                };
                img.onerror = () => {
                    URL.revokeObjectURL(objectUrl);
                    reject(new Error('Unable to decode photo.'));
                };
                img.src = objectUrl;
            }))
            .catch(() => null);
    }

    function roundRectPath(ctx, x, y, w, h, r) {
        const radius = Math.min(r, w / 2, h / 2);
        ctx.beginPath();
        ctx.moveTo(x + radius, y);
        ctx.arcTo(x + w, y, x + w, y + h, radius);
        ctx.arcTo(x + w, y + h, x, y + h, radius);
        ctx.arcTo(x, y + h, x, y, radius);
        ctx.arcTo(x, y, x + w, y, radius);
        ctx.closePath();
    }

    function truncateText(ctx, text, maxWidth) {
        const str = String(text || '');
        if (ctx.measureText(str).width <= maxWidth) return str;
        let out = str;
        while (out.length > 1 && ctx.measureText(out + '…').width > maxWidth) {
            out = out.slice(0, -1);
        }
        return out + '…';
    }

    function wrapText(ctx, text, x, y, maxWidth, lineHeight, maxLines) {
        const words = String(text || '').split(/\s+/);
        let line = '';
        let currentY = y;
        let linesDrawn = 0;

        for (let i = 0; i < words.length; i++) {
            const testLine = line ? line + ' ' + words[i] : words[i];
            if (ctx.measureText(testLine).width > maxWidth && line) {
                linesDrawn++;
                if (maxLines && linesDrawn >= maxLines) {
                    ctx.fillText(truncateText(ctx, line + ' ' + words.slice(i).join(' '), maxWidth), x, currentY);
                    return currentY + lineHeight;
                }
                ctx.fillText(line, x, currentY);
                line = words[i];
                currentY += lineHeight;
            } else {
                line = testLine;
            }
        }
        if (line) {
            ctx.fillText(line, x, currentY);
            currentY += lineHeight;
        }
        return currentY;
    }

    function drawCoverImage(ctx, img, x, y, w, h) {
        const imgRatio = img.naturalWidth / (img.naturalHeight || 1);
        const boxRatio = w / h;
        let sx = 0, sy = 0, sw = img.naturalWidth, sh = img.naturalHeight;

        if (imgRatio > boxRatio) {
            sw = img.naturalHeight * boxRatio;
            sx = (img.naturalWidth - sw) / 2;
        } else {
            sh = img.naturalWidth / boxRatio;
            sy = Math.min((img.naturalHeight - sh) * 0.25, img.naturalHeight - sh);
        }
        ctx.drawImage(img, sx, sy, sw, sh, x, y, w, h);
    }

    function drawCardBackground(ctx) {
        // Fond dégradé bleu marine scientifique
        const grad = ctx.createLinearGradient(0, 0, CARD_W, CARD_H);
        grad.addColorStop(0, '#030e21');
        grad.addColorStop(0.5, '#071f47');
        grad.addColorStop(1, '#0b336b');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, CARD_W, CARD_H);

        // Halo cyan en haut à droite
        const glow1 = ctx.createRadialGradient(CARD_W * 0.88, CARD_H * 0.14, 10, CARD_W * 0.88, CARD_H * 0.14, 430);
        glow1.addColorStop(0, 'rgba(56, 189, 248, 0.30)');
        glow1.addColorStop(1, 'rgba(56, 189, 248, 0)');
        ctx.fillStyle = glow1;
        ctx.fillRect(0, 0, CARD_W, CARD_H);

        // Halo bleu en bas à gauche
        const glow2 = ctx.createRadialGradient(CARD_W * 0.14, CARD_H * 0.90, 10, CARD_W * 0.14, CARD_H * 0.90, 380);
        glow2.addColorStop(0, 'rgba(14, 165, 233, 0.22)');
        glow2.addColorStop(1, 'rgba(14, 165, 233, 0)');
        ctx.fillStyle = glow2;
        ctx.fillRect(0, 0, CARD_W, CARD_H);

        // Orbites géométriques subtiles
        ctx.save();
        ctx.strokeStyle = 'rgba(125, 211, 252, 0.10)';
        ctx.lineWidth = 1.5;
        [220, 300, 380].forEach((rad) => {
            ctx.beginPath();
            ctx.arc(CARD_W * 0.90, CARD_H * 0.08, rad, 0, Math.PI * 2);
            ctx.stroke();
        });
        ctx.restore();

        // Reflet subtil diagonal
        const sheen = ctx.createLinearGradient(0, 0, CARD_W, CARD_H);
        sheen.addColorStop(0, 'rgba(255,255,255,0.06)');
        sheen.addColorStop(0.35, 'rgba(255,255,255,0)');
        sheen.addColorStop(0.7, 'rgba(56,189,248,0)');
        sheen.addColorStop(1, 'rgba(56,189,248,0.08)');
        ctx.fillStyle = sheen;
        ctx.fillRect(0, 0, CARD_W, CARD_H);
    }

    function drawNeutralAvatarFallback(ctx, x, y, w, h) {
        const bg = ctx.createLinearGradient(x, y, x + w, y + h);
        bg.addColorStop(0, '#0b2545');
        bg.addColorStop(1, '#133b6e');
        ctx.fillStyle = bg;
        ctx.fillRect(x, y, w, h);

        ctx.fillStyle = '#60a5fa';
        ctx.beginPath();
        ctx.arc(x + w / 2, y + h * 0.37, w * 0.19, 0, Math.PI * 2);
        ctx.fill();

        ctx.beginPath();
        ctx.arc(x + w / 2, y + h * 0.96, w * 0.36, Math.PI, 0);
        ctx.fill();
    }

    function drawQrIntoRect(ctx, text, x, y, size) {
        roundRectPath(ctx, x, y, size, size, 14);
        ctx.fillStyle = '#ffffff';
        ctx.fill();

        const qrCanvas = document.createElement('canvas');
        const pad = Math.round(size * 0.06);
        global.CSLMDBQr.drawToCanvas(qrCanvas, text, {
            size: size - pad * 2,
            quietZone: 2,
            darkColor: '#041229',
            lightColor: '#ffffff'
        });
        ctx.drawImage(qrCanvas, x + pad, y + pad, size - pad * 2, size - pad * 2);
    }

    /**
     * Dessine le RECTO ou le VERSO sur un Canvas 300 DPI (1011 x 638).
     */
    async function renderSideCanvas(cardData, side) {
        const canvas = document.createElement('canvas');
        canvas.width = CARD_W;
        canvas.height = CARD_H;
        const ctx = canvas.getContext('2d');

        if (document.fonts && document.fonts.ready) {
            try { await document.fonts.ready; } catch (_) {}
        }

        const [logoImg, photoImg] = await Promise.all([
            loadImage(cardData.logoUrl),
            side === 'recto'
                ? (cardData.photoProxyUrl
                    ? loadImageAsBlob(cardData.photoProxyUrl)
                    : loadImage(cardData.photoUrl))
                : Promise.resolve(null)
        ]);

        // Découpe coins arrondis
        ctx.save();
        roundRectPath(ctx, 2, 2, CARD_W - 4, CARD_H - 4, 30);
        ctx.clip();

        drawCardBackground(ctx);

        const st = statusMeta(cardData.statutCode);
        const profileType = normalizeProfileType(cardData.profileType);
        const isProf = profileType === 'professeur';
        const isAutre = profileType === 'autre';

        if (side === 'recto') {
            // === PARTIE SUPÉRIEURE ===
            const logoSize = 96;
            const logoX = 42;
            const logoY = 30;

            // Anneau lumineux du logo
            ctx.save();
            const ringGrad = ctx.createLinearGradient(logoX, logoY, logoX + logoSize, logoY + logoSize);
            ringGrad.addColorStop(0, '#38bdf8');
            ringGrad.addColorStop(0.5, '#ffffff');
            ringGrad.addColorStop(1, '#0284c7');
            ctx.fillStyle = ringGrad;
            ctx.beginPath();
            ctx.arc(logoX + logoSize / 2, logoY + logoSize / 2, logoSize / 2 + 3, 0, Math.PI * 2);
            ctx.fill();

            ctx.beginPath();
            ctx.arc(logoX + logoSize / 2, logoY + logoSize / 2, logoSize / 2, 0, Math.PI * 2);
            ctx.clip();
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(logoX, logoY, logoSize, logoSize);
            if (logoImg) {
                ctx.drawImage(logoImg, logoX, logoY, logoSize, logoSize);
            }
            ctx.restore();

            ctx.fillStyle = '#ffffff';
            ctx.font = '800 30px "Outfit", Arial, sans-serif';
            ctx.fillText('CLUB SCIENTIFIQUE', 158, 72);

            ctx.fillStyle = '#7dd3fc';
            ctx.font = '600 18px "Outfit", Arial, sans-serif';
            ctx.fillText('LYCÉE MABA DIAKHOU BA', 158, 102);

            // Badge CARTE OFFICIELLE DE MEMBRE
            const badgeText = 'CARTE OFFICIELLE DE MEMBRE';
            ctx.font = '700 15px "Outfit", Arial, sans-serif';
            const badgeW = ctx.measureText(badgeText).width + 36;
            const badgeX = CARD_W - 42 - badgeW;
            const badgeY = 54;
            roundRectPath(ctx, badgeX, badgeY, badgeW, 38, 19);
            ctx.fillStyle = 'rgba(56, 189, 248, 0.16)';
            ctx.fill();
            ctx.strokeStyle = 'rgba(125, 211, 252, 0.5)';
            ctx.lineWidth = 1.5;
            ctx.stroke();
            ctx.fillStyle = '#e0f2fe';
            ctx.fillText(badgeText, badgeX + 18, badgeY + 24);

            // Filet séparateur supérieur
            ctx.strokeStyle = 'rgba(125, 211, 252, 0.28)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(42, 146);
            ctx.lineTo(CARD_W - 42, 146);
            ctx.stroke();

            // === PARTIE CENTRALE ===
            const photoX = 44;
            const photoY = 172;
            const photoW = 186;
            const photoH = 222;

            // Cadre lumineux photo
            const frameGrad = ctx.createLinearGradient(photoX, photoY, photoX + photoW, photoY + photoH);
            frameGrad.addColorStop(0, '#38bdf8');
            frameGrad.addColorStop(0.55, '#64ffda');
            frameGrad.addColorStop(1, '#1d4ed8');
            roundRectPath(ctx, photoX - 4, photoY - 4, photoW + 8, photoH + 8, 20);
            ctx.fillStyle = frameGrad;
            ctx.fill();

            ctx.save();
            roundRectPath(ctx, photoX, photoY, photoW, photoH, 16);
            ctx.clip();
            if (photoImg && photoImg.naturalWidth > 0) {
                drawCoverImage(ctx, photoImg, photoX, photoY, photoW, photoH);
            } else {
                drawNeutralAvatarFallback(ctx, photoX, photoY, photoW, photoH);
            }
            ctx.restore();

            // Identité
            const idX = 264;
            const maxIdW = CARD_W - idX - 44;

            if (isProf) {
                // Mention officielle PROFESSEUR bien visible au-dessus du nom
                const profTag = 'PROFESSEUR';
                ctx.font = '800 16px "Outfit", Arial, sans-serif';
                const profTagW = ctx.measureText(profTag).width + 34;
                roundRectPath(ctx, idX, 174, profTagW, 34, 17);
                ctx.fillStyle = 'rgba(245, 158, 11, 0.24)';
                ctx.fill();
                ctx.strokeStyle = '#fbbf24';
                ctx.lineWidth = 1.6;
                ctx.stroke();
                ctx.fillStyle = '#fde68a';
                ctx.fillText(profTag, idX + 17, 197);
            }

            ctx.fillStyle = '#e0f2fe';
            ctx.font = '600 32px "Outfit", Arial, sans-serif';
            ctx.fillText(truncateText(ctx, cardData.prenom, maxIdW), idX, isProf ? 248 : 232);

            ctx.fillStyle = '#ffffff';
            ctx.font = '800 44px "Outfit", Arial, sans-serif';
            ctx.fillText(truncateText(ctx, String(cardData.nom || '').toUpperCase(), maxIdW), idX, isProf ? 298 : 286);

            // Badge Numéro de membre
            const numText = cardData.numeroMembre || 'CSLMDB-EN-ATTENTE';
            ctx.font = '700 24px "Space Mono", Consolas, monospace';
            const numW = ctx.measureText(numText).width + 32;
            const numY = isProf ? 324 : 314;
            roundRectPath(ctx, idX, numY, numW, 48, 10);
            ctx.fillStyle = 'rgba(2, 16, 36, 0.78)';
            ctx.fill();
            ctx.strokeStyle = 'rgba(100, 255, 218, 0.45)';
            ctx.lineWidth = 1.5;
            ctx.stroke();
            ctx.fillStyle = '#64ffda';
            ctx.fillText(numText, idX + 16, numY + 32);

            // Pilule de statut
            ctx.font = '700 17px "Outfit", Arial, sans-serif';
            const stText = st.label;
            const stW = ctx.measureText(stText).width + 44;
            const stX = idX + numW + 14;
            const stY = numY + 6;
            if (stX + stW < CARD_W - 36) {
                roundRectPath(ctx, stX, stY, stW, 36, 18);
                ctx.fillStyle = st.bg;
                ctx.fill();
                ctx.strokeStyle = st.border;
                ctx.lineWidth = 1.5;
                ctx.stroke();
                ctx.fillStyle = st.color;
                ctx.beginPath();
                ctx.arc(stX + 18, stY + 18, 5, 0, Math.PI * 2);
                ctx.fill();
                ctx.fillText(stText, stX + 30, stY + 24);
            }

            // === PARTIE INFÉRIEURE ===
            ctx.strokeStyle = 'rgba(125, 211, 252, 0.22)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(42, 424);
            ctx.lineTo(CARD_W - 42, 424);
            ctx.stroke();

            // Grille métadonnées (gauche) adaptée au profil
            const drawMeta = (label, value, mx, my, maxW) => {
                ctx.fillStyle = '#7dd3fc';
                ctx.font = '700 13px "Outfit", Arial, sans-serif';
                ctx.fillText(label, mx, my);
                ctx.fillStyle = '#ffffff';
                ctx.font = '600 21px "Outfit", Arial, sans-serif';
                ctx.fillText(truncateText(ctx, value, maxW), mx, my + 27);
            };

            if (isProf) {
                drawMeta('PROFESSION', cardData.profession || 'Professeur', 44, 462, 410);
                drawMeta('ANNÉE ACADÉMIQUE', cardData.anneeAcademique || '—', 470, 462, 260);
            } else if (isAutre) {
                drawMeta('FONCTION / PROFESSION', cardData.profession || 'Membre', 44, 462, 410);
                drawMeta('ANNÉE ACADÉMIQUE', cardData.anneeAcademique || '—', 470, 462, 260);
            } else {
                drawMeta('CLASSE', cardData.classe || '—', 44, 462, 220);
                drawMeta('SÉRIE', cardData.serie || '—', 280, 462, 160);
                drawMeta('ANNÉE ACADÉMIQUE', cardData.anneeAcademique || '—', 470, 462, 260);
            }

            drawMeta('ADRESSE E-MAIL', cardData.email || 'Non renseigné', 44, 542, 410);
            drawMeta("STATUT D'ADHÉSION", st.label, 470, 542, 260);

            // QR Code en bas à droite
            if (cardData.verificationUrl) {
                drawQrIntoRect(ctx, cardData.verificationUrl, CARD_W - 42 - 166, 444, 166);
            }
        } else {
            // === VERSO ===
            // Filigrane logo discret
            if (logoImg) {
                ctx.save();
                ctx.globalAlpha = 0.07;
                ctx.drawImage(logoImg, CARD_W * 0.44 - 160, CARD_H * 0.5 - 160, 320, 320);
                ctx.restore();
            }

            // En-tête Verso
            const smLogo = 58;
            ctx.save();
            ctx.beginPath();
            ctx.arc(42 + smLogo / 2, 30 + smLogo / 2, smLogo / 2, 0, Math.PI * 2);
            ctx.clip();
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(42, 30, smLogo, smLogo);
            if (logoImg) ctx.drawImage(logoImg, 42, 30, smLogo, smLogo);
            ctx.restore();

            ctx.fillStyle = '#ffffff';
            ctx.font = '800 22px "Outfit", Arial, sans-serif';
            ctx.fillText('CLUB SCIENTIFIQUE — CSLMDB', 118, 56);
            ctx.fillStyle = '#7dd3fc';
            ctx.font = '600 15px "Outfit", Arial, sans-serif';
            ctx.fillText('LYCÉE MABA DIAKHOU BA', 118, 80);

            ctx.strokeStyle = 'rgba(125, 211, 252, 0.28)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(42, 108);
            ctx.lineTo(CARD_W - 42, 108);
            ctx.stroke();

            // Présentation du club
            const textX = 46;
            const textMaxW = 635;
            ctx.fillStyle = '#e0f2fe';
            ctx.font = '600 14px "Outfit", Arial, sans-serif';
            ctx.fillText('À PROPOS DU CLUB', textX, 152);

            ctx.fillStyle = '#dbeafe';
            ctx.font = '400 20px "Outfit", Arial, sans-serif';
            wrapText(
                ctx,
                "Le Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) réunit des élèves, professeurs et passionnés par les sciences, l'expérimentation, le numérique et l'innovation technologique afin de bâtir les talents scientifiques de demain.",
                textX,
                186,
                textMaxW,
                29,
                4
            );

            // Devise officielle
            const mottoY = 324;
            const mottoGrad = ctx.createLinearGradient(textX, mottoY, textX + textMaxW, mottoY);
            mottoGrad.addColorStop(0, 'rgba(14, 165, 233, 0.28)');
            mottoGrad.addColorStop(1, 'rgba(100, 255, 218, 0.14)');
            roundRectPath(ctx, textX, mottoY, textMaxW, 58, 10);
            ctx.fillStyle = mottoGrad;
            ctx.fill();
            ctx.fillStyle = '#64ffda';
            ctx.fillRect(textX, mottoY, 6, 58);

            ctx.fillStyle = '#64ffda';
            ctx.font = '800 22px "Outfit", Arial, sans-serif';
            ctx.fillText('SCIENCE  –  INNOVATION  –  EXCELLENCE', textX + 24, mottoY + 37);

            // Rappel personnel & non transférable
            ctx.fillStyle = '#94a3b8';
            ctx.font = '400 17px "Outfit", Arial, sans-serif';
            wrapText(
                ctx,
                "Cette carte officielle est strictement personnelle et non transférable. Elle demeure la propriété du CSLMDB et peut être vérifiée à tout moment en scannant le QR code ci-contre.",
                textX,
                428,
                textMaxW,
                25,
                3
            );

            // QR Code de vérification (à droite)
            const qrSize = 236;
            const qrX = CARD_W - 48 - qrSize;
            const qrY = 174;
            if (cardData.verificationUrl) {
                drawQrIntoRect(ctx, cardData.verificationUrl, qrX, qrY, qrSize);
            }
            ctx.fillStyle = '#7dd3fc';
            ctx.font = '700 14px "Space Mono", Consolas, monospace';
            ctx.textAlign = 'center';
            ctx.fillText('SCANNER POUR VÉRIFIER', qrX + qrSize / 2, qrY + qrSize + 30);
            ctx.textAlign = 'left';

            // Pied de carte Verso
            ctx.strokeStyle = 'rgba(125, 211, 252, 0.22)';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(42, 548);
            ctx.lineTo(CARD_W - 42, 548);
            ctx.stroke();

            ctx.fillStyle = '#93c5fd';
            ctx.font = '700 16px "Space Mono", Consolas, monospace';
            ctx.fillText('N° ' + (cardData.numeroMembre || '—'), 46, 590);

            ctx.textAlign = 'right';
            ctx.fillText('ANNÉE ' + (cardData.anneeAcademique || '') + '  •  ÉMISE LE ' + (cardData.dateEmission || ''), CARD_W - 46, 590);
            ctx.textAlign = 'left';
        }

        ctx.restore();

        // Bordure lumineuse extérieure
        roundRectPath(ctx, 2, 2, CARD_W - 4, CARD_H - 4, 30);
        ctx.strokeStyle = 'rgba(125, 211, 252, 0.55)';
        ctx.lineWidth = 3;
        ctx.stroke();

        return canvas;
    }

    /**
     * Télécharge la carte en image PNG Haute Définition (Recto + Verso).
     */
    async function renderPngBlob(cardData) {
        const [recto, verso] = await Promise.all([
            renderSideCanvas(cardData, 'recto'),
            renderSideCanvas(cardData, 'verso')
        ]);

        const pad = 48;
        const headerH = 56;
        const gap = 58;
        const sheet = document.createElement('canvas');
        sheet.width = CARD_W + pad * 2;
        sheet.height = pad + headerH + CARD_H + gap + CARD_H + pad;
        const ctx = sheet.getContext('2d');

        ctx.fillStyle = '#020c1b';
        ctx.fillRect(0, 0, sheet.width, sheet.height);

        ctx.fillStyle = '#7dd3fc';
        ctx.font = '700 22px "Outfit", Arial, sans-serif';
        ctx.fillText('CARTE OFFICIELLE DE MEMBRE CSLMDB — RECTO', pad, pad + 26);
        ctx.drawImage(recto, pad, pad + headerH);

        ctx.fillStyle = '#7dd3fc';
        ctx.fillText('VERSO & VÉRIFICATION QR CODE', pad, pad + headerH + CARD_H + 38);
        ctx.drawImage(verso, pad, pad + headerH + CARD_H + gap);

        return await new Promise((resolve) => {
            sheet.toBlob((blob) => resolve(blob), 'image/png');
        });
    }

    async function downloadPNG(cardData) {
        const blob = await renderPngBlob(cardData);
        if (!blob) {
            throw new Error('Impossible de créer le fichier PNG de la carte.');
        }
        const url = URL.createObjectURL(blob);
        const safeNum = (cardData.numeroMembre || 'membre').replace(/[^a-zA-Z0-9_-]/g, '');
        const link = document.createElement('a');
        link.download = 'carte-cslmdb-' + safeNum + '.png';
        link.href = url;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 4000);
    }

    /**
     * Génère un PDF 1.4 natif haute qualité (300 DPI) prêt à imprimer (format A4, cartes à l'échelle exacte 85.6mm x 53.98mm).
     * Aucune bibliothèque CDN requise : fonctionne sur tous les navigateurs modernes (Android, iOS, Desktop).
     */
    function buildPrintPdfBytes(rectoJpegBytes, versoJpegBytes, cardWpx, cardHpx, titleText) {
        // Page A4 en points PDF (72 pt = 25.4 mm => 595.28 x 841.89 pt)
        const pageW = 595.28;
        const pageH = 841.89;
        // Dimensions physiques exactes ISO ID-1 (85.6mm x 53.98mm) agrandies proprement à l'échelle 1:1
        // 85.6mm = 242.65 pt, 53.98mm = 153.01 pt
        // On propose une mise en page centrée très lisible : taille réelle ISO ID-1 (242.65 x 153.01 pt)
        // + repères de découpe professionnels.
        const cardPtW = 242.65;
        const cardPtH = 153.01;
        const cardX = (pageW - cardPtW) / 2;
        const rectoY = 515;
        const versoY = 285;

        const enc = new TextEncoder();
        const ascii = (s) => enc.encode(s);

        function sanitizePdfText(str) {
            return String(str || '')
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .replace(/[()\\]/g, '')
                .replace(/[^\x20-\x7E]/g, ' ');
        }

        const safeTitle = sanitizePdfText(titleText);

        // Repères de découpe + titres + placement des 2 images HD
        const contentLines = [
            'q',
            '0.06 0.15 0.30 rg',
            'BT /F1 14 Tf 145 770 Td (CLUB SCIENTIFIQUE DU LYCEE MABA DIAKHOU BA) Tj ET',
            '0.35 0.45 0.58 rg',
            'BT /F1 10 Tf 168 750 Td (' + safeTitle + ') Tj ET',
            'BT /F1 9 Tf ' + cardX.toFixed(2) + ' ' + (rectoY + cardPtH + 14).toFixed(2) + ' Td (RECTO - Format officiel 85,6 x 54 mm) Tj ET',
            'BT /F1 9 Tf ' + cardX.toFixed(2) + ' ' + (versoY + cardPtH + 14).toFixed(2) + ' Td (VERSO - Format officiel 85,6 x 54 mm) Tj ET',
            'BT /F1 8 Tf 150 220 Td (Conseil impression : imprimer a echelle 100% puis decouper suivant les reperes.) Tj ET',
            // Repères de découpe gris clair
            '0.65 0.72 0.80 RG 0.5 w',
            // Recto crop marks
            (cardX - 10).toFixed(2) + ' ' + rectoY.toFixed(2) + ' m ' + (cardX - 3).toFixed(2) + ' ' + rectoY.toFixed(2) + ' l S',
            (cardX + cardPtW + 3).toFixed(2) + ' ' + rectoY.toFixed(2) + ' m ' + (cardX + cardPtW + 10).toFixed(2) + ' ' + rectoY.toFixed(2) + ' l S',
            (cardX - 10).toFixed(2) + ' ' + (rectoY + cardPtH).toFixed(2) + ' m ' + (cardX - 3).toFixed(2) + ' ' + (rectoY + cardPtH).toFixed(2) + ' l S',
            (cardX + cardPtW + 3).toFixed(2) + ' ' + (rectoY + cardPtH).toFixed(2) + ' m ' + (cardX + cardPtW + 10).toFixed(2) + ' ' + (rectoY + cardPtH).toFixed(2) + ' l S',
            // Verso crop marks
            (cardX - 10).toFixed(2) + ' ' + versoY.toFixed(2) + ' m ' + (cardX - 3).toFixed(2) + ' ' + versoY.toFixed(2) + ' l S',
            (cardX + cardPtW + 3).toFixed(2) + ' ' + versoY.toFixed(2) + ' m ' + (cardX + cardPtW + 10).toFixed(2) + ' ' + versoY.toFixed(2) + ' l S',
            (cardX - 10).toFixed(2) + ' ' + (versoY + cardPtH).toFixed(2) + ' m ' + (cardX - 3).toFixed(2) + ' ' + (versoY + cardPtH).toFixed(2) + ' l S',
            (cardX + cardPtW + 3).toFixed(2) + ' ' + (versoY + cardPtH).toFixed(2) + ' m ' + (cardX + cardPtW + 10).toFixed(2) + ' ' + (versoY + cardPtH).toFixed(2) + ' l S',
            // Image Recto
            'q ' + cardPtW.toFixed(2) + ' 0 0 ' + cardPtH.toFixed(2) + ' ' + cardX.toFixed(2) + ' ' + rectoY.toFixed(2) + ' cm /ImRecto Do Q',
            // Image Verso
            'q ' + cardPtW.toFixed(2) + ' 0 0 ' + cardPtH.toFixed(2) + ' ' + cardX.toFixed(2) + ' ' + versoY.toFixed(2) + ' cm /ImVerso Do Q',
            'Q'
        ].join('\n');

        const contentBytes = ascii(contentLines);

        const parts = [];
        const offsets = [0];
        let cursor = 0;

        function pushBytes(arr) {
            parts.push(arr);
            cursor += arr.length;
        }

        function pushStr(str) {
            pushBytes(ascii(str));
        }

        // Header PDF 1.4 + marqueur binaire
        pushBytes(new Uint8Array([0x25, 0x50, 0x44, 0x46, 0x2d, 0x31, 0x2e, 0x34, 0x0a, 0x25, 0xe2, 0xe3, 0xcf, 0xd3, 0x0a]));

        // Obj 1 : Catalog
        offsets.push(cursor);
        pushStr('1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');

        // Obj 2 : Pages
        offsets.push(cursor);
        pushStr('2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n');

        // Obj 3 : Page A4
        offsets.push(cursor);
        pushStr(
            '3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' +
            pageW.toFixed(2) + ' ' + pageH.toFixed(2) +
            '] /Resources << /Font << /F1 4 0 R >> /XObject << /ImRecto 5 0 R /ImVerso 6 0 R >> >> /Contents 7 0 R >>\nendobj\n'
        );

        // Obj 4 : Font Helvetica-Bold
        offsets.push(cursor);
        pushStr('4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n');

        // Obj 5 : Image Recto (JPEG DCTDecode)
        offsets.push(cursor);
        pushStr(
            '5 0 obj\n<< /Type /XObject /Subtype /Image /Width ' + cardWpx +
            ' /Height ' + cardHpx +
            ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' +
            rectoJpegBytes.length + ' >>\nstream\n'
        );
        pushBytes(rectoJpegBytes);
        pushStr('\nendstream\nendobj\n');

        // Obj 6 : Image Verso (JPEG DCTDecode)
        offsets.push(cursor);
        pushStr(
            '6 0 obj\n<< /Type /XObject /Subtype /Image /Width ' + cardWpx +
            ' /Height ' + cardHpx +
            ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' +
            versoJpegBytes.length + ' >>\nstream\n'
        );
        pushBytes(versoJpegBytes);
        pushStr('\nendstream\nendobj\n');

        // Obj 7 : Content stream
        offsets.push(cursor);
        pushStr('7 0 obj\n<< /Length ' + contentBytes.length + ' >>\nstream\n');
        pushBytes(contentBytes);
        pushStr('\nendstream\nendobj\n');

        // Table xref
        const xrefOffset = cursor;
        pushStr('xref\n0 8\n0000000000 65535 f \n');
        for (let i = 1; i <= 7; i++) {
            pushStr(String(offsets[i]).padStart(10, '0') + ' 00000 n \n');
        }

        // Trailer
        pushStr('trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n' + xrefOffset + '\n%%EOF\n');

        const total = parts.reduce((acc, p) => acc + p.length, 0);
        const merged = new Uint8Array(total);
        let pos = 0;
        for (let i = 0; i < parts.length; i++) {
            merged.set(parts[i], pos);
            pos += parts[i].length;
        }
        return merged;
    }

    function canvasToJpegBytes(canvas, quality) {
        // Pour éviter tout artefact transparent dans JPEG, aplatir sur fond blanc propre
        const flat = document.createElement('canvas');
        flat.width = canvas.width;
        flat.height = canvas.height;
        const fctx = flat.getContext('2d');
        fctx.fillStyle = '#ffffff';
        fctx.fillRect(0, 0, flat.width, flat.height);
        fctx.drawImage(canvas, 0, 0);

        const dataUrl = flat.toDataURL('image/jpeg', quality || 0.95);
        const b64 = dataUrl.split(',')[1];
        const bin = atob(b64);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) {
            bytes[i] = bin.charCodeAt(i);
        }
        return bytes;
    }

    /**
     * Télécharge la carte officielle en PDF haute qualité (Recto + Verso).
     */
    async function renderPdfBlob(cardData) {
        const [recto, verso] = await Promise.all([
            renderSideCanvas(cardData, 'recto'),
            renderSideCanvas(cardData, 'verso')
        ]);

        const rectoJpg = canvasToJpegBytes(recto, 0.96);
        const versoJpg = canvasToJpegBytes(verso, 0.96);

        const title = 'Carte officielle ' + (cardData.numeroMembre || '') + ' - ' + (cardData.prenom || '') + ' ' + (cardData.nom || '');
        const pdfBytes = buildPrintPdfBytes(rectoJpg, versoJpg, CARD_W, CARD_H, title);
        return new Blob([pdfBytes], { type: 'application/pdf' });
    }

    async function downloadPDF(cardData) {
        const blob = await renderPdfBlob(cardData);
        const url = URL.createObjectURL(blob);

        const safeNum = (cardData.numeroMembre || 'membre').replace(/[^a-zA-Z0-9_-]/g, '');
        const link = document.createElement('a');
        link.download = 'carte-cslmdb-' + safeNum + '.pdf';
        link.href = url;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 4000);
    }

    /**
     * Imprime la carte officielle (Recto + Verso à l'échelle exacte ISO ID-1 85.6mm x 53.98mm).
     */
    async function printCard(cardData) {
        const [recto, verso] = await Promise.all([
            renderSideCanvas(cardData, 'recto'),
            renderSideCanvas(cardData, 'verso')
        ]);

        const rectoUrl = recto.toDataURL('image/png');
        const versoUrl = verso.toDataURL('image/png');
        const title = escapeHtml(((cardData.prenom || '') + ' ' + (cardData.nom || '')).trim() + ' — ' + (cardData.numeroMembre || ''));

        const iframe = document.createElement('iframe');
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow.document;
        doc.open();
        doc.write(`<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Impression Carte CSLMDB — ${title}</title>
<style>
  @page { size: A4 portrait; margin: 18mm; }
  body { font-family: Arial, sans-serif; color: #0f172a; text-align: center; margin: 0; padding: 10mm 0; }
  h1 { font-size: 14pt; margin: 0 0 4pt; letter-spacing: 0.04em; }
  p.sub { font-size: 9.5pt; color: #475569; margin: 0 0 18mm; }
  .sheet-card { margin: 0 auto 16mm; width: 85.6mm; }
  .sheet-label { font-size: 8.5pt; color: #334155; text-align: left; margin-bottom: 3mm; font-weight: bold; }
  .sheet-card img { width: 85.6mm; height: 53.98mm; display: block; border-radius: 3.18mm; box-shadow: 0 0 0 0.25mm #cbd5e1; }
  .hint { font-size: 8pt; color: #64748b; margin-top: 8mm; }
</style>
</head>
<body>
  <h1>CLUB SCIENTIFIQUE DU LYCÉE MABA DIAKHOU BA</h1>
  <p class="sub">Carte officielle de membre — ${title}</p>
  <div class="sheet-card">
    <div class="sheet-label">RECTO (Format officiel 85,6 × 54 mm)</div>
    <img src="${rectoUrl}" alt="Recto">
  </div>
  <div class="sheet-card">
    <div class="sheet-label">VERSO (Format officiel 85,6 × 54 mm)</div>
    <img src="${versoUrl}" alt="Verso">
  </div>
  <p class="hint">Conseil : imprimez à l'échelle 100 % pour respecter le format officiel ISO ID-1.</p>
</body>
</html>`);
        doc.close();

        setTimeout(() => {
            try {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            } finally {
                setTimeout(() => iframe.remove(), 2500);
            }
        }, 250);
    }

    /**
     * Monte le widget interactif complet (Recto / Verso + boutons PDF, Image & Impression) dans un conteneur DOM.
     */
    function mount(container, cardData, options) {
        const el = typeof container === 'string' ? document.querySelector(container) : container;
        if (!el || !cardData) return null;

        const opts = Object.assign({
            showDownloadButtons: true,
            showVerifyLink: true
        }, options || {});

        const st = statusMeta(cardData.statutCode);
        const profileType = normalizeProfileType(cardData.profileType);
        const isProf = profileType === 'professeur';
        const isAutre = profileType === 'autre';
        const fullName = escapeHtml((cardData.prenom || '') + ' ' + (cardData.nom || ''));

        const roleBadgeHtml = isProf
            ? '<div class="mb-1"><span class="cslmdb-role-pill role-professeur"><i class="fas fa-chalkboard-teacher"></i> PROFESSEUR</span></div>'
            : '';

        let topMetaHtml = '';
        if (isProf) {
            topMetaHtml = `
                <div class="cslmdb-meta-item span-2">
                    <div class="cslmdb-meta-label">Profession</div>
                    <div class="cslmdb-meta-value" title="${escapeHtml(cardData.profession || 'Professeur')}">${escapeHtml(cardData.profession || 'Professeur')}</div>
                </div>
                <div class="cslmdb-meta-item">
                    <div class="cslmdb-meta-label">Année</div>
                    <div class="cslmdb-meta-value">${escapeHtml(cardData.anneeAcademique || '—')}</div>
                </div>
            `;
        } else if (isAutre) {
            topMetaHtml = `
                <div class="cslmdb-meta-item span-2">
                    <div class="cslmdb-meta-label">Fonction / Profession</div>
                    <div class="cslmdb-meta-value" title="${escapeHtml(cardData.profession || 'Membre')}">${escapeHtml(cardData.profession || 'Membre')}</div>
                </div>
                <div class="cslmdb-meta-item">
                    <div class="cslmdb-meta-label">Année</div>
                    <div class="cslmdb-meta-value">${escapeHtml(cardData.anneeAcademique || '—')}</div>
                </div>
            `;
        } else {
            topMetaHtml = `
                <div class="cslmdb-meta-item">
                    <div class="cslmdb-meta-label">Classe</div>
                    <div class="cslmdb-meta-value">${escapeHtml(cardData.classe || '—')}</div>
                </div>
                <div class="cslmdb-meta-item">
                    <div class="cslmdb-meta-label">Série</div>
                    <div class="cslmdb-meta-value">${escapeHtml(cardData.serie || '—')}</div>
                </div>
                <div class="cslmdb-meta-item">
                    <div class="cslmdb-meta-label">Année</div>
                    <div class="cslmdb-meta-value">${escapeHtml(cardData.anneeAcademique || '—')}</div>
                </div>
            `;
        }

        el.innerHTML = `
            <div class="cslmdb-card-widget">
                <div class="cslmdb-card-tabs" role="tablist" aria-label="Faces de la carte">
                    <button type="button" class="cslmdb-tab-btn active" data-side="recto">
                        <i class="fas fa-id-card"></i> Recto
                    </button>
                    <button type="button" class="cslmdb-tab-btn" data-side="verso">
                        <i class="fas fa-qrcode"></i> Verso
                    </button>
                    <button type="button" class="cslmdb-tab-btn" data-action="flip">
                        <i class="fas fa-sync-alt"></i> Retourner
                    </button>
                </div>

                <div class="cslmdb-card-stage">
                    <div class="cslmdb-card-flipper">
                        <!-- RECTO -->
                        <div class="cslmdb-card-face cslmdb-card-front" aria-label="Recto de la carte de membre de ${fullName}">
                            <div class="cslmdb-card-top">
                                <div class="cslmdb-brand-group">
                                    <div class="cslmdb-logo-ring">
                                        <img src="${escapeHtml(cardData.logoUrl)}" alt="Logo officiel CSLMDB">
                                    </div>
                                    <div class="cslmdb-brand-titles">
                                        <div class="cslmdb-club-title">CLUB SCIENTIFIQUE</div>
                                        <div class="cslmdb-school-title">LYCÉE MABA DIAKHOU BA</div>
                                    </div>
                                </div>
                                <div class="cslmdb-official-pill">CARTE OFFICIELLE DE MEMBRE</div>
                            </div>

                            <div class="cslmdb-card-middle">
                                <div class="cslmdb-photo-frame">
                                    <img src="${escapeHtml(cardData.photoUrl)}" alt="Photo de ${fullName}" onerror="this.src='${escapeHtml(cardData.logoUrl.replace('logo-cslmdb.png', 'default-avatar.svg'))}'">
                                </div>
                                <div class="cslmdb-identity-block">
                                    ${roleBadgeHtml}
                                    <div class="cslmdb-member-firstname">${escapeHtml(cardData.prenom)}</div>
                                    <div class="cslmdb-member-lastname">${escapeHtml(cardData.nom)}</div>
                                    <div class="cslmdb-id-row">
                                        <span class="cslmdb-member-number">${escapeHtml(cardData.numeroMembre)}</span>
                                        <span class="cslmdb-status-pill ${st.cls}">${escapeHtml(st.label)}</span>
                                    </div>
                                </div>
                            </div>

                            <div class="cslmdb-card-bottom">
                                <div class="cslmdb-meta-grid">
                                    ${topMetaHtml}
                                    <div class="cslmdb-meta-item span-2">
                                        <div class="cslmdb-meta-label">E-mail</div>
                                        <div class="cslmdb-meta-value" title="${escapeHtml(cardData.email)}">${escapeHtml(cardData.email || 'Non renseigné')}</div>
                                    </div>
                                    <div class="cslmdb-meta-item">
                                        <div class="cslmdb-meta-label">Statut</div>
                                        <div class="cslmdb-meta-value">${escapeHtml(st.label)}</div>
                                    </div>
                                </div>
                                <div class="cslmdb-qr-box" title="QR Code de vérification officiel">
                                    <canvas data-qr="recto"></canvas>
                                </div>
                            </div>
                        </div>

                        <!-- VERSO -->
                        <div class="cslmdb-card-face cslmdb-card-back" aria-label="Verso de la carte de membre">
                            <img class="cslmdb-card-watermark" src="${escapeHtml(cardData.logoUrl)}" alt="" aria-hidden="true">

                            <div class="cslmdb-card-top">
                                <div class="cslmdb-brand-group">
                                    <div class="cslmdb-logo-ring" style="width:clamp(26px,7cqi,42px);height:clamp(26px,7cqi,42px);">
                                        <img src="${escapeHtml(cardData.logoUrl)}" alt="Logo CSLMDB">
                                    </div>
                                    <div class="cslmdb-brand-titles">
                                        <div class="cslmdb-club-title" style="font-size:clamp(9px,2.2cqi,13px);">CLUB SCIENTIFIQUE — CSLMDB</div>
                                        <div class="cslmdb-school-title">LYCÉE MABA DIAKHOU BA</div>
                                    </div>
                                </div>
                                <div class="cslmdb-official-pill">VÉRIFICATION OFFICIELLE</div>
                            </div>

                            <div class="cslmdb-back-body">
                                <div class="cslmdb-back-info">
                                    <p class="cslmdb-back-desc">
                                        Le Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB) réunit élèves, professeurs et passionnés pour promouvoir la culture scientifique, la recherche, le numérique et l'innovation.
                                    </p>
                                    <div class="cslmdb-motto-banner">SCIENCE – INNOVATION – EXCELLENCE</div>
                                    <p class="cslmdb-back-notice">
                                        Cette carte est strictement personnelle et non transférable. Elle demeure la propriété du CSLMDB et son authenticité peut être vérifiée à tout moment via le QR code ci-contre.
                                    </p>
                                </div>
                                <div class="cslmdb-back-qr-col">
                                    <div class="cslmdb-qr-box-lg">
                                        <canvas data-qr="verso"></canvas>
                                    </div>
                                    <div class="cslmdb-qr-caption">Scanner pour vérifier</div>
                                </div>
                            </div>

                            <div class="cslmdb-back-footer">
                                <span>N° ${escapeHtml(cardData.numeroMembre)}</span>
                                <span>Année ${escapeHtml(cardData.anneeAcademique)} • Émise le ${escapeHtml(cardData.dateEmission)}</span>
                            </div>
                        </div>
                    </div>
                </div>

                ${opts.showDownloadButtons ? `
                <div class="cslmdb-card-actions">
                    <button type="button" class="btn cslmdb-btn-pdf" data-export="pdf">
                        <i class="fas fa-file-pdf"></i> Télécharger en PDF
                    </button>
                    <button type="button" class="btn cslmdb-btn-png" data-export="png">
                        <i class="fas fa-image"></i> Télécharger en image
                    </button>
                    <button type="button" class="btn cslmdb-btn-print" data-export="print">
                        <i class="fas fa-print"></i> Imprimer
                    </button>
                    ${opts.showVerifyLink && cardData.verificationUrl ? `
                    <a href="${escapeHtml(cardData.verificationUrl)}" target="_blank" rel="noopener" class="btn cslmdb-btn-verify">
                        <i class="fas fa-shield-alt"></i> Page de vérification
                    </a>` : ''}
                </div>
                ` : ''}
            </div>
        `;

        // Dessiner les 2 QR codes
        if (cardData.verificationUrl && global.CSLMDBQr) {
            const qrRecto = el.querySelector('canvas[data-qr="recto"]');
            const qrVerso = el.querySelector('canvas[data-qr="verso"]');
            if (qrRecto) global.CSLMDBQr.drawToCanvas(qrRecto, cardData.verificationUrl, { size: 180, quietZone: 2 });
            if (qrVerso) global.CSLMDBQr.drawToCanvas(qrVerso, cardData.verificationUrl, { size: 220, quietZone: 2 });
        }

        // Gestion Recto / Verso
        const flipper = el.querySelector('.cslmdb-card-flipper');
        const btnRecto = el.querySelector('[data-side="recto"]');
        const btnVerso = el.querySelector('[data-side="verso"]');
        const btnFlip = el.querySelector('[data-action="flip"]');

        function setSide(isBack) {
            flipper.classList.toggle('is-flipped', isBack);
            if (btnRecto) btnRecto.classList.toggle('active', !isBack);
            if (btnVerso) btnVerso.classList.toggle('active', isBack);
        }

        if (btnRecto) btnRecto.addEventListener('click', () => setSide(false));
        if (btnVerso) btnVerso.addEventListener('click', () => setSide(true));
        if (btnFlip) btnFlip.addEventListener('click', () => setSide(!flipper.classList.contains('is-flipped')));

        // Gestion Exports PDF, PNG & Impression avec indicateur de chargement
        const pdfBtn = el.querySelector('[data-export="pdf"]');
        const pngBtn = el.querySelector('[data-export="png"]');
        const printBtn = el.querySelector('[data-export="print"]');

        if (pdfBtn) {
            pdfBtn.addEventListener('click', async () => {
                const orig = pdfBtn.innerHTML;
                pdfBtn.disabled = true;
                pdfBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Génération PDF...';
                try {
                    await downloadPDF(cardData);
                } catch (err) {
                    console.error('Erreur export PDF:', err);
                    alert('Impossible de générer le PDF pour le moment.');
                } finally {
                    pdfBtn.disabled = false;
                    pdfBtn.innerHTML = orig;
                }
            });
        }

        if (pngBtn) {
            pngBtn.addEventListener('click', async () => {
                const orig = pngBtn.innerHTML;
                pngBtn.disabled = true;
                pngBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Génération image...';
                try {
                    await downloadPNG(cardData);
                } catch (err) {
                    console.error('Erreur export PNG:', err);
                    alert("Impossible de générer l'image pour le moment.");
                } finally {
                    pngBtn.disabled = false;
                    pngBtn.innerHTML = orig;
                }
            });
        }

        if (printBtn) {
            printBtn.addEventListener('click', async () => {
                const orig = printBtn.innerHTML;
                printBtn.disabled = true;
                printBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Préparation...';
                try {
                    await printCard(cardData);
                } catch (err) {
                    console.error('Erreur impression:', err);
                    alert("Impossible de préparer l'impression pour le moment.");
                } finally {
                    printBtn.disabled = false;
                    printBtn.innerHTML = orig;
                }
            });
        }

        return { setSide };
    }

    global.CSLMDBCard = {
        mount: mount,
        renderSideCanvas: renderSideCanvas,
        renderPngBlob: renderPngBlob,
        renderPdfBlob: renderPdfBlob,
        downloadPNG: downloadPNG,
        downloadPDF: downloadPDF,
        printCard: printCard,
        buildPrintPdfBytes: buildPrintPdfBytes
    };
})(window);
