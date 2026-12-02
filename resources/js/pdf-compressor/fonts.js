// The fonts a PDF carries, cut down to what its pages show. A font embedded whole (as Word, a browser or a
// scanner's software often does) brings every glyph it has and tables for laying text out — Arabic joining and
// ligatures (GSUB), kerning and mark placement (GPOS, GDEF, kern), bitmaps for small screen sizes (EBDT, EBLC), a
// digital signature (DSIG), a licence written out in several languages — none of which a PDF uses: its text is
// already laid out, glyph by glyph, where it stands on the page. In a merged file that can weigh more than the
// pictures. So, as a desktop tool does:
//   1. only the tables that draw the glyphs, measure them and tell which is which are kept, and of the font's
//      names only those that name it;
//   2. a font whose text could be read in full (usage.js) keeps only the glyphs shown (and those they are built
//      from) — found by glyph number for a font shown by Identity-H or -V, as most are now, and through the font's
//      own character map, every way a viewer may read it, for a TrueType font shown by character code; the others
//      are emptied where they stand, so every glyph keeps its number and the pages need no change.
// The text looks and searches as before. A font of another kind (a collection, Type 1, bare CFF, a variable font)
// is left as it was, and so are the glyphs of a font whose codes are given other names (Differences).
import { zlibSync } from 'fflate';
import { PDFArray, PDFDict, PDFName, PDFNumber, PDFRawStream, PDFRef, decodePDFRawStream } from 'pdf-lib';

// What a viewer needs from a TrueType or OpenType font in a PDF: its outlines (glyf and loca, or CFF), its metrics
// (head, hhea, hmtx, maxp; vhea and vmtx for vertical text), its hinting (cvt, fpgm, prep, gasp), and how codes map
// to glyphs and names (cmap, post, name, OS/2).
// Hinting: instructions for fitting the outlines to a screen's pixels at small sizes.
const HINTING_TABLES = new Set(['cvt ', 'fpgm', 'prep']);

export const KEPT_TABLES = new Set(['cmap', 'glyf', 'loca', 'head', 'hhea', 'hmtx', 'maxp', 'cvt ', 'fpgm', 'prep', 'gasp', 'post', 'name', 'OS/2', 'CFF ', 'CFF2', 'VORG', 'vhea', 'vmtx']);

// The names kept: copyright, family, style, identifier, full name, version, PostScript name.
const KEPT_NAMES = 6;

const N = (name) => PDFName.of(name);

// Each font program in the document cut down, when that makes it smaller. `usage` is usage.js's reading of the
// pages (or null: every glyph kept); without `hinting`, the fonts' instructions for drawing small text on coarse
// screens go too (a viewer then draws the outlines as they are, as a Mac always does). Returns how many were.
export async function trimFonts(context, usage, pause, { hinting = true } = {}) {
    const programs = glyphsInUse(context, usage);
    let trimmed = 0;

    for (const [ref, glyphs] of programs) {
        const stream = context.lookup(ref);

        if (! (stream instanceof PDFRawStream)) {
            continue;
        }

        try {
            const font = trimFont(decodePDFRawStream(stream).decode(), glyphs, { hinting });

            if (font) {
                const packed = zlibSync(font, { level: 9 });

                if (packed.length < stream.contents.length) {
                    const dict = stream.dict.clone(context);
                    dict.delete(N('DecodeParms'));
                    dict.set(N('Filter'), N('FlateDecode'));
                    dict.set(N('Length'), PDFNumber.of(packed.length));

                    // Length1 is the size of a TrueType program; a FontFile3 (OpenType) has none.
                    if (dict.has(N('Length1'))) {
                        dict.set(N('Length1'), PDFNumber.of(font.length));
                    }

                    context.assign(ref, PDFRawStream.of(dict, packed));
                    trimmed++;
                }
            }
        } catch (error) {
            // Left as it was.
            console.warn('Compress PDF: a font left as it was', ref.toString(), error);
        }

        await pause();
    }

    return trimmed;
}

// Each font program (FontFile2, FontFile3) by its reference, with what its pages show — { gids: glyph numbers,
// codes: one-byte character codes, to be found in the font's character map } — or null when every glyph is to stay (a font read by character code, one also shown where the text could not be read, one not seen
// shown at all).
export function glyphsInUse(context, usage) {
    const programs = new Map();
    // Font descriptors whose glyphs are known, each with the glyph numbers shown.
    const known = new Map();
    const lookup = (object) => (object instanceof PDFRef ? context.lookup(object) : object);

    const visit = (object) => {
        if (object instanceof PDFArray) {
            object.asArray().forEach(visit);

            return;
        }

        if (! (object instanceof PDFDict)) {
            return;
        }

        const subtype = object.get(N('Subtype'));
        const glyphs = ! usage?.fontsSure ? null : subtype === N('Type0') ? cidGlyphs(object, usage, lookup) : subtype === N('TrueType') ? codeGlyphs(object, usage, lookup) : null;

        if (glyphs) {
            const merged = known.get(glyphs.descriptor) ?? { gids: new Set(), codes: new Set() };
            glyphs.gids?.forEach((gid) => merged.gids.add(gid));
            glyphs.codes?.forEach((code) => merged.codes.add(code));
            known.set(glyphs.descriptor, merged);
        }

        for (const key of ['FontFile2', 'FontFile3']) {
            const ref = object.get(N(key));

            if (ref instanceof PDFRef) {
                const descriptors = programs.get(ref.toString()) ?? { ref, descriptors: new Set() };
                descriptors.descriptors.add(object);
                programs.set(ref.toString(), descriptors);
            }
        }

        // A font descriptor can sit inside a font's dictionary (a descendant font), not in an object of its own.
        for (const value of object.values()) {
            if (! (value instanceof PDFRef)) {
                visit(value);
            }
        }
    };

    for (const [, object] of context.enumerateIndirectObjects()) {
        visit(object instanceof PDFRawStream ? object.dict : object);
    }

    const result = new Map();

    for (const { ref, descriptors } of programs.values()) {
        let glyphs = { gids: new Set(), codes: new Set() };

        for (const descriptor of descriptors) {
            const shown = known.get(descriptor);

            if (! shown) {
                glyphs = null;
                break;
            }

            shown.gids.forEach((gid) => glyphs.gids.add(gid));
            shown.codes.forEach((code) => glyphs.codes.add(code));
        }

        result.set(ref, glyphs && (glyphs.gids.size || glyphs.codes.size) ? glyphs : null);
    }

    return result;
}

// The glyphs a Type 0 font shows, by glyph number, with the descriptor of its font program — or null when that
// cannot be told for sure (not shown by Identity-H/V with a TrueType font, or shown where its text was not read).
function cidGlyphs(font, usage, lookup) {
    const encoding = font.get(N('Encoding'));

    if (encoding !== N('Identity-H') && encoding !== N('Identity-V')) {
        return null;
    }

    const descendants = lookup(font.get(N('DescendantFonts')));
    const cidFont = descendants instanceof PDFArray ? lookup(descendants.get(0)) : null;
    const descriptor = cidFont instanceof PDFDict ? lookup(cidFont.get(N('FontDescriptor'))) : null;

    if (! (descriptor instanceof PDFDict) || cidFont.get(N('Subtype')) !== N('CIDFontType2') || ! descriptor.has(N('FontFile2'))) {
        return null;
    }

    const codes = usage.fonts.get(font);

    if (codes === null) {
        return null;
    }

    // CID to glyph: the same number, or as the map stream says (two bytes a CID).
    const map = lookup(cidFont.get(N('CIDToGIDMap')));
    let table = null;

    if (map instanceof PDFRawStream) {
        table = decodePDFRawStream(map).decode();
    } else if (map !== undefined && map !== N('Identity')) {
        return null;
    }

    const gids = new Set();

    for (const code of codes ?? []) {
        if (code < 0x10000) {
            continue;
        }

        const cid = code - 0x10000;
        gids.add(table ? (table[cid * 2] << 8) | table[cid * 2 + 1] : cid);
    }

    return { descriptor, gids };
}

// The character codes a TrueType font (one byte a character) shows, with its descriptor — or null when they may be
// read otherwise than by a standard encoding (Differences), or shown where its text was not read.
function codeGlyphs(font, usage, lookup) {
    const descriptor = lookup(font.get(N('FontDescriptor')));
    const encoding = lookup(font.get(N('Encoding')));

    if (! (descriptor instanceof PDFDict) || ! descriptor.has(N('FontFile2')) || (encoding instanceof PDFDict && encoding.has(N('Differences')))) {
        return null;
    }

    const codes = usage.fonts.get(font);

    if (codes === null) {
        return null;
    }

    return { descriptor, codes: new Set([...(codes ?? [])].filter((code) => code < 0x100)) };
}

// The font with only the tables kept, its names cut down, and — when `glyphs` ({ gids, codes }) is given — every
// glyph not shown emptied; its checksums made right. Null when there is nothing to take away, or it is not a font this can read.
export function trimFont(bytes, glyphs = null, { hinting = true } = {}) {
    if (bytes.length < 12) {
        return null;
    }

    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    const version = view.getUint32(0);

    // TrueType (1.0 or 'true') or OpenType with CFF ('OTTO'); a collection ('ttcf') or anything else stays.
    if (version !== 0x00010000 && version !== 0x74727565 && version !== 0x4f54544f) {
        return null;
    }

    const count = view.getUint16(4);

    if (12 + count * 16 > bytes.length) {
        return null;
    }

    const tables = new Map();

    for (let i = 0; i < count; i++) {
        const at = 12 + i * 16;
        const tag = String.fromCharCode(bytes[at], bytes[at + 1], bytes[at + 2], bytes[at + 3]);
        const offset = view.getUint32(at + 8);
        const length = view.getUint32(at + 12);

        if (offset + length > bytes.length) {
            return null;
        }

        tables.set(tag, bytes.subarray(offset, offset + length));
    }

    // A variable font draws its default instance from glyf alone, but its variations would be gone: left whole.
    // A font without the tables that draw it is not one to touch either.
    if (tables.has('fvar') || ! tables.has('head') || ! (tables.has('glyf') || tables.has('CFF ') || tables.has('CFF2'))) {
        return null;
    }

    let changed = false;
    const kept = new Map();

    for (const [tag, data] of tables) {
        if (KEPT_TABLES.has(tag) && (hinting || ! HINTING_TABLES.has(tag))) {
            kept.set(tag, data);
        } else {
            changed = true;
        }
    }

    const names = kept.has('name') ? trimNames(kept.get('name')) : null;

    if (names) {
        kept.set('name', names);
        changed = true;
    }

    const wanted = glyphs ? glyphsOf(glyphs, kept.get('cmap')) : null;

    if (kept.has('glyf') && kept.has('loca') && kept.has('maxp') && (wanted || ! hinting)) {
        const subset = keepGlyphs(kept.get('glyf'), kept.get('loca'), kept.get('head'), kept.get('maxp'), wanted, hinting);

        if (subset) {
            kept.set('glyf', subset.glyf);
            kept.set('loca', subset.loca);
            changed = true;

            if (subset.kept && kept.has('hmtx') && kept.has('hhea')) {
                kept.set('hmtx', blankMetrics(kept.get('hmtx'), kept.get('hhea'), subset.kept));
            }
        }
    }

    return changed ? build(version, kept) : null;
}

// The glyph numbers shown: those given, and those the codes given may be read as, every way a viewer may look a
// one-byte code up in the font's character map — straight (Mac Roman, or a symbol font's F0xx), or as the character
// WinAnsi or Mac Roman gives it. Null when there are codes and no character map to read them by.
function glyphsOf({ gids, codes }, cmap) {
    const wanted = new Set(gids);

    if (! codes.size) {
        return wanted;
    }

    const maps = cmap ? characterMaps(cmap) : [];

    if (! maps.length) {
        return null;
    }

    for (const code of codes) {
        const keys = new Set([code, 0xf000 | code, 0xf100 | code, 0xf200 | code, WIN_ANSI[code] ?? code, MAC_ROMAN[code] ?? code]);

        for (const map of maps) {
            for (const key of keys) {
                const gid = map(key);

                if (gid) {
                    wanted.add(gid);
                }
            }
        }
    }

    return wanted;
}

// Each subtable of the font's cmap it can read (formats 0, 4, 6 and 12) as a lookup: character → glyph (0: none).
function characterMaps(table) {
    const view = new DataView(table.buffer, table.byteOffset, table.byteLength);
    const maps = [];

    if (table.length < 4) {
        return maps;
    }

    const count = view.getUint16(2);

    for (let i = 0; i < count && 4 + i * 8 + 8 <= table.length; i++) {
        const at = view.getUint32(4 + i * 8 + 4);

        if (at + 6 > table.length) {
            continue;
        }

        const format = view.getUint16(at);

        if (format === 0) {
            maps.push((code) => (code < 256 && at + 6 + code < table.length ? table[at + 6 + code] : 0));
        } else if (format === 4) {
            const segments = view.getUint16(at + 6) / 2;
            const ends = at + 14;
            const starts = ends + segments * 2 + 2;
            const deltas = starts + segments * 2;
            const ranges = deltas + segments * 2;

            if (ranges + segments * 2 > table.length) {
                continue;
            }

            maps.push((code) => {
                for (let s = 0; s < segments; s++) {
                    if (code > view.getUint16(ends + s * 2)) {
                        continue;
                    }

                    const start = view.getUint16(starts + s * 2);

                    if (code < start) {
                        return 0;
                    }

                    const delta = view.getUint16(deltas + s * 2);
                    const range = view.getUint16(ranges + s * 2);

                    if (! range) {
                        return (code + delta) & 0xffff;
                    }

                    const glyphAt = ranges + s * 2 + range + (code - start) * 2;
                    const glyph = glyphAt + 2 <= table.length ? view.getUint16(glyphAt) : 0;

                    return glyph ? (glyph + delta) & 0xffff : 0;
                }

                return 0;
            });
        } else if (format === 6 && at + 10 <= table.length) {
            const first = view.getUint16(at + 6);
            const entries = view.getUint16(at + 8);
            maps.push((code) => (code >= first && code < first + entries && at + 12 + (code - first) * 2 <= table.length ? view.getUint16(at + 10 + (code - first) * 2) : 0));
        } else if (format === 12 && at + 16 <= table.length) {
            const groups = view.getUint32(at + 12);
            maps.push((code) => {
                for (let g = 0; g < groups && at + 28 + g * 12 <= table.length; g++) {
                    const start = view.getUint32(at + 16 + g * 12);
                    const end = view.getUint32(at + 20 + g * 12);

                    if (code >= start && code <= end) {
                        return view.getUint32(at + 24 + g * 12) + (code - start);
                    }
                }

                return 0;
            });
        }
    }

    return maps;
}

// The characters of WinAnsi's and Mac Roman's upper halves, where they are not Latin-1's.
const WIN_ANSI = {
    0x80: 0x20ac, 0x82: 0x201a, 0x83: 0x0192, 0x84: 0x201e, 0x85: 0x2026, 0x86: 0x2020, 0x87: 0x2021, 0x88: 0x02c6, 0x89: 0x2030,
    0x8a: 0x0160, 0x8b: 0x2039, 0x8c: 0x0152, 0x8e: 0x017d, 0x91: 0x2018, 0x92: 0x2019, 0x93: 0x201c, 0x94: 0x201d, 0x95: 0x2022,
    0x96: 0x2013, 0x97: 0x2014, 0x98: 0x02dc, 0x99: 0x2122, 0x9a: 0x0161, 0x9b: 0x203a, 0x9c: 0x0153, 0x9e: 0x017e, 0x9f: 0x0178,
};

const MAC_ROMAN = Object.fromEntries(
    [
        0xc4, 0xc5, 0xc7, 0xc9, 0xd1, 0xd6, 0xdc, 0xe1, 0xe0, 0xe2, 0xe4, 0xe3, 0xe5, 0xe7, 0xe9, 0xe8, 0xea, 0xeb, 0xed, 0xec, 0xee, 0xef, 0xf1, 0xf3, 0xf2,
        0xf4, 0xf6, 0xf5, 0xfa, 0xf9, 0xfb, 0xfc, 0x2020, 0xb0, 0xa2, 0xa3, 0xa7, 0x2022, 0xb6, 0xdf, 0xae, 0xa9, 0x2122, 0xb4, 0xa8, 0x2260, 0xc6, 0xd8,
        0x221e, 0xb1, 0x2264, 0x2265, 0xa5, 0xb5, 0x2202, 0x2211, 0x220f, 0x3c0, 0x222b, 0xaa, 0xba, 0x3a9, 0xe6, 0xf8, 0xbf, 0xa1, 0xac, 0x221a, 0x192,
        0x2248, 0x2206, 0xab, 0xbb, 0x2026, 0xa0, 0xc0, 0xc3, 0xd5, 0x152, 0x153, 0x2013, 0x2014, 0x201c, 0x201d, 0x2018, 0x2019, 0xf7, 0x25ca, 0xff,
        0x178, 0x2044, 0x20ac, 0x2039, 0x203a, 0xfb01, 0xfb02, 0x2021, 0xb7, 0x201a, 0x201e, 0x2030, 0xc2, 0xca, 0xc1, 0xcb, 0xc8, 0xcd, 0xce, 0xcf, 0xcc,
        0xd3, 0xd4, 0xf8ff, 0xd2, 0xda, 0xdb, 0xd9, 0x131, 0x2c6, 0x2dc, 0xaf, 0x2d8, 0x2d9, 0x2da, 0xb8, 0x2dd, 0x2db, 0x2c7,
    ].map((character, i) => [0x80 + i, character]),
);

// The font written out from its tables, in tag order, each on a four-byte boundary, with its checksums.
function build(version, tables) {
    const tags = [...tables.keys()].sort();
    const headerSize = 12 + tags.length * 16;
    const size = tags.reduce((sum, tag) => sum + ((tables.get(tag).length + 3) & ~3), headerSize);
    const out = new Uint8Array(size);
    const view = new DataView(out.buffer);
    const power = 2 ** Math.floor(Math.log2(tags.length));

    view.setUint32(0, version);
    view.setUint16(4, tags.length);
    view.setUint16(6, power * 16);
    view.setUint16(8, Math.log2(power));
    view.setUint16(10, tags.length * 16 - power * 16);

    let offset = headerSize;
    let headAt = -1;

    tags.forEach((tag, i) => {
        const data = tables.get(tag);
        out.set(data, offset);

        if (tag === 'head' && data.length >= 12) {
            headAt = offset;
            view.setUint32(offset + 8, 0); // checkSumAdjustment, set once the whole font is summed
        }

        const entry = 12 + i * 16;

        for (let c = 0; c < 4; c++) {
            out[entry + c] = tag.charCodeAt(c);
        }

        view.setUint32(entry + 4, checksum(out, offset, data.length));
        view.setUint32(entry + 8, offset);
        view.setUint32(entry + 12, data.length);
        offset += (data.length + 3) & ~3;
    });

    if (headAt >= 0) {
        view.setUint32(headAt + 8, (0xb1b0afba - checksum(out, 0, out.length)) >>> 0);
    }

    return out;
}

// glyf and loca with only `wanted` glyphs (and glyph 0, and the parts of composite glyphs) kept, the rest empty —
// every glyph kept when `wanted` is null — and, without `hinting`, each simple glyph's instructions taken out.
// Null when the tables cannot be read, or nothing would change. `kept` says which glyphs stayed (null: all).
function keepGlyphs(glyf, loca, head, maxp, wanted, hinting) {
    if (head.length < 54 || maxp.length < 6) {
        return null;
    }

    const long = new DataView(head.buffer, head.byteOffset, head.byteLength).getInt16(50) === 1;
    const numGlyphs = new DataView(maxp.buffer, maxp.byteOffset, maxp.byteLength).getUint16(4);
    const locaView = new DataView(loca.buffer, loca.byteOffset, loca.byteLength);

    if (loca.length < (numGlyphs + 1) * (long ? 4 : 2)) {
        return null;
    }

    const offsetOf = (gid) => (long ? locaView.getUint32(gid * 4) : locaView.getUint16(gid * 2) * 2);
    const glyfView = new DataView(glyf.buffer, glyf.byteOffset, glyf.byteLength);

    const keep = new Set([0]);
    const queue = wanted ? [...wanted].filter((gid) => gid < numGlyphs) : Array.from({ length: numGlyphs }, (_, gid) => gid);

    while (queue.length) {
        const gid = queue.pop();

        if (keep.has(gid) && gid !== 0) {
            continue;
        }

        keep.add(gid);
        const start = offsetOf(gid);
        const end = offsetOf(gid + 1);

        if (end - start < 10 || end > glyf.length) {
            continue;
        }

        // A composite glyph: built from other glyphs, which are kept too.
        if (glyfView.getInt16(start) < 0) {
            let at = start + 10;
            let flags;

            do {
                if (at + 4 > end) {
                    return null;
                }

                flags = glyfView.getUint16(at);
                const component = glyfView.getUint16(at + 2);

                if (component < numGlyphs && ! keep.has(component)) {
                    queue.push(component);
                }

                at += 4 + (flags & 0x1 ? 4 : 2) + (flags & 0x8 ? 2 : flags & 0x40 ? 4 : flags & 0x80 ? 8 : 0);
            } while (flags & 0x20);
        }
    }

    if (keep.size >= numGlyphs && hinting) {
        return null;
    }

    let size = 0;

    for (const gid of keep) {
        size += (Math.max(0, offsetOf(gid + 1) - offsetOf(gid)) + 3) & ~3;
    }

    const newGlyf = new Uint8Array(size);
    const newLoca = new Uint8Array(loca.length);
    const newLocaView = new DataView(newLoca.buffer);
    let at = 0;

    for (let gid = 0; gid <= numGlyphs; gid++) {
        long ? newLocaView.setUint32(gid * 4, at) : newLocaView.setUint16(gid * 2, at / 2);

        if (gid < numGlyphs && keep.has(gid)) {
            const start = offsetOf(gid);
            const end = Math.min(offsetOf(gid + 1), glyf.length);

            if (end > start) {
                const data = hinting ? glyf.subarray(start, end) : withoutInstructions(glyf.subarray(start, end));
                newGlyf.set(data, at);
                at += (data.length + 3) & ~3;
            }
        }
    }

    // Whatever the old loca table held past the glyphs (some fonts pad it) stays as zeros.
    return { glyf: newGlyf.subarray(0, at), loca: newLoca, kept: keep.size < numGlyphs ? keep : null };
}

// A simple glyph with its instructions taken out (a composite one, or one that cannot be read, as it was).
function withoutInstructions(glyph) {
    if (glyph.length < 12) {
        return glyph;
    }

    const view = new DataView(glyph.buffer, glyph.byteOffset, glyph.byteLength);
    const contours = view.getInt16(0);

    if (contours < 0 || 10 + contours * 2 + 2 > glyph.length) {
        return glyph;
    }

    const at = 10 + contours * 2;
    const length = view.getUint16(at);

    if (! length || at + 2 + length > glyph.length) {
        return glyph;
    }

    const out = new Uint8Array(glyph.length - length);
    out.set(glyph.subarray(0, at + 2));
    out.set(glyph.subarray(at + 2 + length), at + 2);
    out[at] = 0;
    out[at + 1] = 0;

    return out;
}

// hmtx with the advance and side bearing of every glyph not kept set to 0: nothing draws them any more.
function blankMetrics(hmtx, hhea, kept) {
    if (hhea.length < 36) {
        return hmtx;
    }

    const metrics = new DataView(hhea.buffer, hhea.byteOffset, hhea.byteLength).getUint16(34);
    const out = hmtx.slice();
    const view = new DataView(out.buffer);

    for (let gid = 0; gid < metrics && gid * 4 + 4 <= out.length; gid++) {
        if (! kept.has(gid)) {
            view.setUint32(gid * 4, 0);
        }
    }

    return out;
}

// The name table with only the names that name the font (no licence, description, URLs …); null when there is
// nothing to take away or it is not one this can read.
function trimNames(table) {
    if (table.length < 6) {
        return null;
    }

    const view = new DataView(table.buffer, table.byteOffset, table.byteLength);
    const format = view.getUint16(0);
    const count = view.getUint16(2);
    const storage = view.getUint16(4);

    if (format !== 0 || 6 + count * 12 > table.length) {
        return null;
    }

    const records = [];

    for (let i = 0; i < count; i++) {
        const at = 6 + i * 12;
        const record = {
            head: table.subarray(at, at + 8),
            nameId: view.getUint16(at + 6),
            length: view.getUint16(at + 8),
            offset: view.getUint16(at + 10),
        };

        if (storage + record.offset + record.length > table.length) {
            return null;
        }

        if (record.nameId <= KEPT_NAMES) {
            records.push(record);
        }
    }

    if (records.length === count) {
        return null;
    }

    const stringsAt = 6 + records.length * 12;
    const out = new Uint8Array(stringsAt + records.reduce((sum, record) => sum + record.length, 0));
    const outView = new DataView(out.buffer);
    outView.setUint16(0, 0);
    outView.setUint16(2, records.length);
    outView.setUint16(4, stringsAt);

    let offset = 0;

    records.forEach((record, i) => {
        const at = 6 + i * 12;
        out.set(record.head, at);
        outView.setUint16(at + 8, record.length);
        outView.setUint16(at + 10, offset);
        out.set(table.subarray(storage + record.offset, storage + record.offset + record.length), stringsAt + offset);
        offset += record.length;
    });

    return out;
}

// The sum of a run of the font as big-endian 32-bit words, zero-padded to a whole word.
function checksum(bytes, offset, length) {
    let sum = 0;
    const end = offset + ((length + 3) & ~3);

    for (let i = offset; i < end; i += 4) {
        sum = (sum + (((bytes[i] ?? 0) << 24) | ((bytes[i + 1] ?? 0) << 16) | ((bytes[i + 2] ?? 0) << 8) | (bytes[i + 3] ?? 0))) >>> 0;
    }

    return sum;
}
