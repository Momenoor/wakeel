// Run by tests/Feature/CompressPdfFontsTest.php: Compress PDF's font trimming (fonts.js), its reading of the pages
// (usage.js) and its sizing of pictures (compress.js's plan) on a small PDF made here, printed as JSON.
// node tests/js/compress-pdf.mjs <a TrueType font>
import fs from 'node:fs';
import { PDFDocument, PDFName, decodePDFRawStream } from 'pdf-lib';
import { LEVELS, plan } from '../../resources/js/pdf-compressor/compress.js';
import { glyphsInUse, trimFont, trimFonts } from '../../resources/js/pdf-compressor/fonts.js';
import { readUsage } from '../../resources/js/pdf-compressor/usage.js';

const N = (name) => PDFName.of(name);
const fontBytes = new Uint8Array(fs.readFileSync(process.argv[2]));

// The tables of a font, with each table's checksum and the whole font's checked.
function readFont(bytes) {
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    const tables = {};
    let sum = 0;

    for (let i = 0; i < bytes.length; i += 4) {
        sum = (sum + (((bytes[i] ?? 0) << 24) | ((bytes[i + 1] ?? 0) << 16) | ((bytes[i + 2] ?? 0) << 8) | (bytes[i + 3] ?? 0))) >>> 0;
    }

    for (let i = 0; i < view.getUint16(4); i++) {
        const at = 12 + i * 16;
        const tag = String.fromCharCode(...bytes.subarray(at, at + 4));
        tables[tag] = { offset: view.getUint32(at + 8), length: view.getUint32(at + 12) };
    }

    const head = tables.head.offset;
    const long = view.getInt16(head + 50) === 1;
    const glyphs = view.getUint16(tables.maxp.offset + 4);
    const loca = (gid) => (long ? view.getUint32(tables.loca.offset + gid * 4) : view.getUint16(tables.loca.offset + gid * 2) * 2);
    const drawn = [];

    for (let gid = 0; gid < glyphs; gid++) {
        if (loca(gid + 1) > loca(gid)) {
            drawn.push(gid);
        }
    }

    return { tags: Object.keys(tables).sort(), checksumOk: sum === 0xb1b0afba, glyphs, drawn };
}

async function makePdf({ formWithoutResources = false } = {}) {
    const doc = await PDFDocument.create();
    const context = doc.context;
    const program = context.register(context.flateStream(fontBytes, { Length1: fontBytes.length }));

    // Shown by glyph number (Identity-H): glyphs 36, 37 and 38 ("A", "B", "C" in Liberation Sans).
    const cidFont = context.register(
        context.obj({
            Type: 'Font',
            Subtype: 'Type0',
            BaseFont: 'AAAAAA+LiberationSans',
            Encoding: 'Identity-H',
            DescendantFonts: [
                context.obj({
                    Type: 'Font',
                    Subtype: 'CIDFontType2',
                    BaseFont: 'AAAAAA+LiberationSans',
                    CIDSystemInfo: { Registry: context.obj('Adobe'), Ordering: context.obj('Identity'), Supplement: 0 },
                    CIDToGIDMap: 'Identity',
                    FontDescriptor: context.obj({ Type: 'FontDescriptor', FontName: 'AAAAAA+LiberationSans', Flags: 32, FontFile2: program }),
                }),
            ],
        }),
    );

    // A second copy of the same program, shown by character code (WinAnsi): "Hi".
    const copy = context.register(context.flateStream(fontBytes, { Length1: fontBytes.length }));
    const simpleFont = context.register(
        context.obj({
            Type: 'Font',
            Subtype: 'TrueType',
            BaseFont: 'BBBBBB+LiberationSans',
            Encoding: 'WinAnsiEncoding',
            FirstChar: 32,
            LastChar: 126,
            FontDescriptor: context.obj({ Type: 'FontDescriptor', FontName: 'BBBBBB+LiberationSans', Flags: 32, FontFile2: copy }),
        }),
    );

    // A scan 3000 × 3000 shown an inch square, and one 1000 × 1000 never shown on a page.
    const picture = (side) => context.register(context.stream(new Uint8Array(4000), { Type: 'XObject', Subtype: 'Image', Width: side, Height: side, BitsPerComponent: 8, ColorSpace: 'DeviceRGB', Filter: 'DCTDecode' }));
    const scan = picture(3000);
    const unshown = picture(1000);

    const form = context.register(
        context.flateStream(formWithoutResources ? 'BT /F1 12 Tf <0027> Tj ET' : 'q 2 0 0 2 0 0 cm /Im1 Do Q', {
            Type: 'XObject',
            Subtype: 'Form',
            BBox: [0, 0, 100, 100],
            ...(formWithoutResources ? {} : { Resources: { XObject: { Im1: scan } } }),
        }),
    );

    const page = doc.addPage([595, 842]);
    page.node.set(N('Resources'), context.obj({ Font: { F1: cidFont, F2: simpleFont }, XObject: { Im1: scan, Fm1: form } }));
    page.node.set(
        N('Contents'),
        context.register(context.flateStream('BT /F1 12 Tf 72 700 Td <00240025> Tj [<0026> -20 <0024>] TJ ET BT /F2 12 Tf (Hi) Tj ET q 72 0 0 72 100 100 cm /Im1 Do Q q 0.5 0 0 0.5 0 0 cm /Fm1 Do Q')),
    );

    if (formWithoutResources) {
        // A form reached from nowhere that shows text without saying where its fonts are.
        context.register(context.flateStream('BT /F9 12 Tf <0030> Tj ET', { Type: 'XObject', Subtype: 'Form', BBox: [0, 0, 10, 10] }));
    }

    return { doc, program, copy, scan, unshown, cidFont };
}

const result = {};

// Reading the pages.
{
    const { doc, program, copy, scan, unshown, cidFont } = await makePdf();
    const usage = await readUsage(doc, async () => {});
    result.fontsSure = usage.fontsSure;
    result.cidCodes = [...usage.fonts.get(doc.context.lookup(cidFont))].filter((code) => code >= 0x10000).map((code) => code - 0x10000).sort((a, b) => a - b);
    result.scanShown = usage.pictures.get(scan.toString());
    result.unshownKnown = usage.pictures.has(unshown.toString());

    const glyphs = glyphsInUse(doc.context, usage);
    result.programGids = [...glyphs.get(program).gids].sort((a, b) => a - b);
    result.copyCodes = [...glyphs.get(copy).codes].sort((a, b) => a - b);

    // The pictures sized: the scan to the level's dpi of the inch it is shown at, the one never shown by the longest side.
    const image = (ref) => doc.context.lookup(ref);
    result.plans = Object.fromEntries(
        Object.entries(LEVELS).map(([level, settings]) => {
            const shown = plan(doc.context, image(scan), settings, usage.pictures.get(scan.toString()));
            const other = plan(doc.context, image(unshown), settings, usage.pictures.get(unshown.toString()));

            return [level, { scan: [shown.w, shown.h], unshown: [other.w, other.h] }];
        }),
    );

    // The fonts cut down, in the document.
    const before = { program: doc.context.lookup(program).contents.length, copy: doc.context.lookup(copy).contents.length };
    result.trimmed = await trimFonts(doc.context, usage, async () => {}, { hinting: false });
    const after = (ref) => readFont(decodePDFRawStream(doc.context.lookup(ref)).decode());
    result.cidFontAfter = after(program);
    result.simpleFontAfter = after(copy);
    result.smaller = doc.context.lookup(program).contents.length < before.program && doc.context.lookup(copy).contents.length < before.copy;
    result.length1Right = doc.context.lookup(program).dict.get(N('Length1')).asNumber() === decodePDFRawStream(doc.context.lookup(program)).decode().length;

    // Still a PDF that loads.
    const saved = await doc.save();
    result.reloads = (await PDFDocument.load(saved)).getPageCount() === 1;
}

// The font as it came, its tables, and with hinting kept.
result.original = readFont(fontBytes);
const keptHinting = trimFont(fontBytes, { gids: new Set([36]), codes: new Set() });
result.withHinting = readFont(keptHinting);
result.notAFont = trimFont(new Uint8Array([0x74, 0x74, 0x63, 0x66, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0])) === null;

// Text that cannot be followed for sure: every glyph kept.
{
    const { doc, program } = await makePdf({ formWithoutResources: true });
    const usage = await readUsage(doc, async () => {});
    result.unsure = { fontsSure: usage.fontsSure, programGlyphs: glyphsInUse(doc.context, usage).get(program) };
}

console.log(JSON.stringify(result));
