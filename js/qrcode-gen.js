/**
 * CSLMDB QR Code Generator (ISO/IEC 18004 - Byte mode, ECC Level M, Versions 1..14)
 * Zéro dépendance externe : fonctionne 100% hors-ligne, mobile, desktop et export Canvas/PDF.
 */
(function (global) {
    'use strict';

    // Tables ECC Level M pour les versions 1 à 14 : [ecPerBlock, g1Count, g1Data, g2Count, g2Data]
    const ECC_M_TABLE = [
        null,
        [10, 1, 16, 0, 0],  // V1  (14 bytes max)
        [16, 1, 28, 0, 0],  // V2  (26 bytes max)
        [26, 1, 44, 0, 0],  // V3  (42 bytes max)
        [18, 2, 32, 0, 0],  // V4  (62 bytes max)
        [24, 2, 43, 0, 0],  // V5  (84 bytes max)
        [16, 4, 27, 0, 0],  // V6  (106 bytes max)
        [18, 4, 31, 0, 0],  // V7  (122 bytes max)
        [22, 2, 38, 2, 39], // V8  (152 bytes max)
        [22, 3, 36, 2, 37], // V9  (180 bytes max)
        [26, 4, 43, 1, 44], // V10 (213 bytes max)
        [30, 1, 50, 4, 51], // V11 (251 bytes max)
        [22, 6, 36, 2, 37], // V12 (287 bytes max)
        [22, 8, 37, 1, 38], // V13 (331 bytes max)
        [24, 4, 40, 5, 41]  // V14 (362 bytes max)
    ];

    const ALIGN_POS = [
        null,
        [],
        [6, 18],
        [6, 22],
        [6, 26],
        [6, 30],
        [6, 34],
        [6, 22, 38],
        [6, 24, 42],
        [6, 26, 46],
        [6, 28, 50],
        [6, 30, 54],
        [6, 32, 58],
        [6, 34, 62],
        [6, 26, 46, 66]
    ];

    // Arithmétique GF(256) avec polynôme primitif 0x11d
    const GF_EXP = new Uint8Array(512);
    const GF_LOG = new Uint8Array(256);
    (function initGF() {
        let x = 1;
        for (let i = 0; i < 255; i++) {
            GF_EXP[i] = x;
            GF_LOG[x] = i;
            x <<= 1;
            if (x & 0x100) x ^= 0x11d;
        }
        for (let i = 255; i < 512; i++) {
            GF_EXP[i] = GF_EXP[i - 255];
        }
    })();

    function gfMul(a, b) {
        if (a === 0 || b === 0) return 0;
        return GF_EXP[GF_LOG[a] + GF_LOG[b]];
    }

    function rsGeneratorPoly(degree) {
        let poly = new Uint8Array([1]);
        for (let i = 0; i < degree; i++) {
            const next = new Uint8Array(poly.length + 1);
            const factor = GF_EXP[i];
            for (let j = 0; j < poly.length; j++) {
                next[j] ^= poly[j];
                next[j + 1] ^= gfMul(poly[j], factor);
            }
            poly = next;
        }
        return poly;
    }

    function rsComputeRemainder(data, ecCount) {
        const gen = rsGeneratorPoly(ecCount);
        const rem = new Uint8Array(ecCount);
        for (let i = 0; i < data.length; i++) {
            const factor = data[i] ^ rem[0];
            for (let j = 0; j < ecCount - 1; j++) {
                rem[j] = rem[j + 1];
            }
            rem[ecCount - 1] = 0;
            if (factor !== 0) {
                for (let j = 0; j < ecCount; j++) {
                    rem[j] ^= gfMul(gen[j + 1], factor);
                }
            }
        }
        return rem;
    }

    function utf8Bytes(str) {
        if (typeof TextEncoder !== 'undefined') {
            return Array.from(new TextEncoder().encode(str));
        }
        const out = [];
        const encoded = unescape(encodeURIComponent(str));
        for (let i = 0; i < encoded.length; i++) {
            out.push(encoded.charCodeAt(i));
        }
        return out;
    }

    function selectVersion(byteLen) {
        for (let v = 1; v < ECC_M_TABLE.length; v++) {
            const [, g1c, g1d, g2c, g2d] = ECC_M_TABLE[v];
            const totalDataBytes = g1c * g1d + g2c * g2d;
            const headerBits = 4 + (v <= 9 ? 8 : 16);
            const neededBits = headerBits + byteLen * 8;
            if (neededBits <= totalDataBytes * 8) {
                return v;
            }
        }
        throw new Error('Contenu QR trop long (max 362 octets).');
    }

    function buildDataCodewords(bytes, version) {
        const [, g1c, g1d, g2c, g2d] = ECC_M_TABLE[version];
        const totalDataBytes = g1c * g1d + g2c * g2d;
        const bits = [];

        function pushBits(val, len) {
            for (let i = len - 1; i >= 0; i--) {
                bits.push((val >>> i) & 1);
            }
        }

        // Mode Byte (0100)
        pushBits(0b0100, 4);
        // Longueur du message
        pushBits(bytes.length, version <= 9 ? 8 : 16);
        // Données
        for (let i = 0; i < bytes.length; i++) {
            pushBits(bytes[i], 8);
        }
        // Terminateur (jusqu'à 4 bits à 0)
        const capacityBits = totalDataBytes * 8;
        const termLen = Math.min(4, capacityBits - bits.length);
        for (let i = 0; i < termLen; i++) bits.push(0);
        // Alignement sur 8 bits
        while (bits.length % 8 !== 0) bits.push(0);

        const codewords = [];
        for (let i = 0; i < bits.length; i += 8) {
            let b = 0;
            for (let j = 0; j < 8; j++) b = (b << 1) | bits[i + j];
            codewords.push(b);
        }

        // Octets de remplissage alternés 0xEC, 0x11
        let padToggle = true;
        while (codewords.length < totalDataBytes) {
            codewords.push(padToggle ? 0xec : 0x11);
            padToggle = !padToggle;
        }
        return codewords;
    }

    function interleaveCodewords(dataCodewords, version) {
        const [ecLen, g1c, g1d, g2c, g2d] = ECC_M_TABLE[version];
        const dataBlocks = [];
        const ecBlocks = [];
        let offset = 0;

        for (let i = 0; i < g1c; i++) {
            const blk = dataCodewords.slice(offset, offset + g1d);
            offset += g1d;
            dataBlocks.push(blk);
            ecBlocks.push(rsComputeRemainder(blk, ecLen));
        }
        for (let i = 0; i < g2c; i++) {
            const blk = dataCodewords.slice(offset, offset + g2d);
            offset += g2d;
            dataBlocks.push(blk);
            ecBlocks.push(rsComputeRemainder(blk, ecLen));
        }

        const result = [];
        const maxDataLen = Math.max(g1d, g2d);
        for (let i = 0; i < maxDataLen; i++) {
            for (let b = 0; b < dataBlocks.length; b++) {
                if (i < dataBlocks[b].length) {
                    result.push(dataBlocks[b][i]);
                }
            }
        }
        for (let i = 0; i < ecLen; i++) {
            for (let b = 0; b < ecBlocks.length; b++) {
                result.push(ecBlocks[b][i]);
            }
        }
        return result;
    }

    function bchFormat(ecBits, mask) {
        const data = (ecBits << 3) | mask;
        let rem = data;
        for (let i = 0; i < 10; i++) {
            rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
        }
        return ((data << 10) | rem) ^ 0x5412;
    }

    function bchVersion(version) {
        let rem = version;
        for (let i = 0; i < 12; i++) {
            rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
        }
        return (version << 12) | rem;
    }

    function buildMatrix(version, allCodewords) {
        const size = version * 4 + 17;
        const modules = Array.from({ length: size }, () => new Uint8Array(size));
        const isFunc = Array.from({ length: size }, () => new Uint8Array(size));

        function setFunc(x, y, dark) {
            if (x >= 0 && x < size && y >= 0 && y < size) {
                modules[y][x] = dark ? 1 : 0;
                isFunc[y][x] = 1;
            }
        }

        function drawFinder(cx, cy) {
            for (let dy = -4; dy <= 4; dy++) {
                for (let dx = -4; dx <= 4; dx++) {
                    const dist = Math.max(Math.abs(dx), Math.abs(dy));
                    const dark = dist !== 2 && dist !== 4;
                    setFunc(cx + dx, cy + dy, dark);
                }
            }
        }

        function drawAlignment(cx, cy) {
            for (let dy = -2; dy <= 2; dy++) {
                for (let dx = -2; dx <= 2; dx++) {
                    const dist = Math.max(Math.abs(dx), Math.abs(dy));
                    setFunc(cx + dx, cy + dy, dist !== 1);
                }
            }
        }

        // Motifs de recherche
        drawFinder(3, 3);
        drawFinder(size - 4, 3);
        drawFinder(3, size - 4);

        // Motifs de synchronisation
        for (let i = 0; i < size; i++) {
            if (!isFunc[6][i]) setFunc(i, 6, i % 2 === 0);
            if (!isFunc[i][6]) setFunc(6, i, i % 2 === 0);
        }

        // Motifs d'alignement
        const pos = ALIGN_POS[version];
        for (let i = 0; i < pos.length; i++) {
            for (let j = 0; j < pos.length; j++) {
                if ((i === 0 && j === 0) || (i === 0 && j === pos.length - 1) || (i === pos.length - 1 && j === 0)) {
                    continue;
                }
                drawAlignment(pos[i], pos[j]);
            }
        }

        // Réserver les zones de format + module sombre fixe
        for (let i = 0; i <= 5; i++) {
            setFunc(8, i, false);
            setFunc(i, 8, false);
        }
        setFunc(8, 7, false);
        setFunc(8, 8, false);
        setFunc(7, 8, false);
        for (let i = 0; i < 8; i++) {
            setFunc(size - 1 - i, 8, false);
        }
        for (let i = 0; i < 7; i++) {
            setFunc(8, size - 1 - i, false);
        }
        setFunc(8, size - 8, true); // Dark module

        // Informations de version (versions >= 7)
        if (version >= 7) {
            const vBits = bchVersion(version);
            for (let i = 0; i < 18; i++) {
                const bit = ((vBits >>> i) & 1) === 1;
                const a = Math.floor(i / 3);
                const b = size - 11 + (i % 3);
                setFunc(b, a, bit);
                setFunc(a, b, bit);
            }
        }

        // Placement des bits de données en zigzag
        let bitIdx = 0;
        const totalBits = allCodewords.length * 8;
        for (let right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (let vert = 0; vert < size; vert++) {
                const upward = ((right + 1) & 2) === 0;
                const y = upward ? size - 1 - vert : vert;
                for (let j = 0; j < 2; j++) {
                    const x = right - j;
                    if (!isFunc[y][x]) {
                        let dark = 0;
                        if (bitIdx < totalBits) {
                            dark = (allCodewords[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1;
                            bitIdx++;
                        }
                        modules[y][x] = dark;
                    }
                }
            }
        }

        function applyFormatBits(mat, mask) {
            // ECC Level M => 00
            const bits = bchFormat(0b00, mask);
            for (let i = 0; i <= 5; i++) mat[i][8] = (bits >>> i) & 1;
            mat[7][8] = (bits >>> 6) & 1;
            mat[8][8] = (bits >>> 7) & 1;
            mat[8][7] = (bits >>> 8) & 1;
            for (let i = 9; i < 15; i++) mat[8][14 - i] = (bits >>> i) & 1;

            for (let i = 0; i < 8; i++) mat[8][size - 1 - i] = (bits >>> i) & 1;
            for (let i = 8; i < 15; i++) mat[size - 15 + i][8] = (bits >>> i) & 1;
            mat[size - 8][8] = 1;
        }

        function maskBit(mask, x, y) {
            switch (mask) {
                case 0: return (x + y) % 2 === 0;
                case 1: return y % 2 === 0;
                case 2: return x % 3 === 0;
                case 3: return (x + y) % 3 === 0;
                case 4: return (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0;
                case 5: return ((x * y) % 2) + ((x * y) % 3) === 0;
                case 6: return (((x * y) % 2) + ((x * y) % 3)) % 2 === 0;
                case 7: return (((x + y) % 2) + ((x * y) % 3)) % 2 === 0;
                default: return false;
            }
        }

        function penaltyScore(mat) {
            let score = 0;
            // Règle 1 : lignes et colonnes consécutives
            for (let y = 0; y < size; y++) {
                let runColor = mat[y][0], runLen = 1;
                for (let x = 1; x < size; x++) {
                    if (mat[y][x] === runColor) {
                        runLen++;
                        if (runLen === 5) score += 3;
                        else if (runLen > 5) score += 1;
                    } else {
                        runColor = mat[y][x];
                        runLen = 1;
                    }
                }
            }
            for (let x = 0; x < size; x++) {
                let runColor = mat[0][x], runLen = 1;
                for (let y = 1; y < size; y++) {
                    if (mat[y][x] === runColor) {
                        runLen++;
                        if (runLen === 5) score += 3;
                        else if (runLen > 5) score += 1;
                    } else {
                        runColor = mat[y][x];
                        runLen = 1;
                    }
                }
            }
            // Règle 2 : blocs 2x2
            for (let y = 0; y < size - 1; y++) {
                for (let x = 0; x < size - 1; x++) {
                    const c = mat[y][x];
                    if (c === mat[y][x + 1] && c === mat[y + 1][x] && c === mat[y + 1][x + 1]) {
                        score += 3;
                    }
                }
            }
            // Règle 3 : motifs de type finder 1:1:3:1:1
            const p1 = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
            const p2 = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];
            for (let y = 0; y < size; y++) {
                for (let x = 0; x <= size - 11; x++) {
                    let m1 = true, m2 = true;
                    for (let k = 0; k < 11; k++) {
                        if (mat[y][x + k] !== p1[k]) m1 = false;
                        if (mat[y][x + k] !== p2[k]) m2 = false;
                    }
                    if (m1 || m2) score += 40;
                }
            }
            for (let x = 0; x < size; x++) {
                for (let y = 0; y <= size - 11; y++) {
                    let m1 = true, m2 = true;
                    for (let k = 0; k < 11; k++) {
                        if (mat[y + k][x] !== p1[k]) m1 = false;
                        if (mat[y + k][x] !== p2[k]) m2 = false;
                    }
                    if (m1 || m2) score += 40;
                }
            }
            // Règle 4 : équilibre modules sombres/clairs
            let darkCount = 0;
            for (let y = 0; y < size; y++) {
                for (let x = 0; x < size; x++) darkCount += mat[y][x];
            }
            const total = size * size;
            const k = Math.floor(Math.abs(darkCount * 20 - total * 10) / total);
            score += k * 10;
            return score;
        }

        let bestMat = null;
        let bestPenalty = Infinity;
        for (let mask = 0; mask < 8; mask++) {
            const candidate = modules.map((row) => new Uint8Array(row));
            for (let y = 0; y < size; y++) {
                for (let x = 0; x < size; x++) {
                    if (!isFunc[y][x] && maskBit(mask, x, y)) {
                        candidate[y][x] ^= 1;
                    }
                }
            }
            applyFormatBits(candidate, mask);
            const p = penaltyScore(candidate);
            if (p < bestPenalty) {
                bestPenalty = p;
                bestMat = candidate;
            }
        }

        return {
            version: version,
            size: size,
            modules: bestMat,
            get: function (x, y) {
                return bestMat[y][x] === 1;
            }
        };
    }

    function encode(text) {
        const bytes = utf8Bytes(String(text || ''));
        const version = selectVersion(bytes.length);
        const dataCw = buildDataCodewords(bytes, version);
        const allCw = interleaveCodewords(dataCw, version);
        return buildMatrix(version, allCw);
    }

    function drawToCanvas(canvas, text, options) {
        const opts = Object.assign({
            size: 220,
            quietZone: 3,
            darkColor: '#041229',
            lightColor: '#ffffff'
        }, options || {});

        const qr = encode(text);
        const totalModules = qr.size + opts.quietZone * 2;
        const pixelSize = Math.max(opts.size, totalModules * 4);
        const scale = pixelSize / totalModules;

        canvas.width = pixelSize;
        canvas.height = pixelSize;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = opts.lightColor;
        ctx.fillRect(0, 0, pixelSize, pixelSize);

        ctx.fillStyle = opts.darkColor;
        for (let y = 0; y < qr.size; y++) {
            for (let x = 0; x < qr.size; x++) {
                if (qr.get(x, y)) {
                    const rx = Math.floor((x + opts.quietZone) * scale);
                    const ry = Math.floor((y + opts.quietZone) * scale);
                    const rw = Math.ceil((x + opts.quietZone + 1) * scale) - rx;
                    const rh = Math.ceil((y + opts.quietZone + 1) * scale) - ry;
                    ctx.fillRect(rx, ry, rw, rh);
                }
            }
        }
        return qr;
    }

    global.CSLMDBQr = {
        encode: encode,
        drawToCanvas: drawToCanvas
    };
})(window);
