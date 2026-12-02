// How a PDF's pages use its pictures and fonts, read from what draws them (pages, the forms and annotations they
// show, patterns, soft masks, Type 3 glyphs):
//   - the largest size, in inches on the page, each picture is shown at — so it can be kept at the resolution the
//     page needs (so many dots an inch where it stands), not more, as a desktop tool does;
//   - the characters each font is asked to show — so a font embedded whole keeps only its glyphs in use.
// What cannot be followed for sure is said so, and then nothing is taken away for it: a picture shown somewhere
// unmeasured (a pattern, an annotation) is not counted as shown smaller, and once any text could not be read the
// fonts keep every glyph.
import { PDFArray, PDFDict, PDFName, PDFNumber, PDFRawStream, PDFRef, PDFStream, decodePDFRawStream } from 'pdf-lib';

const N = (name) => PDFName.of(name);

// { pictures: Map(ref → { width, height } in inches, or null when also shown where not measured),
//   fonts: Map(font object → Set of the codes it shows), fontsSure }
export async function readUsage(doc, pause) {
    const context = doc.context;
    const pictures = new Map();
    const fonts = new Map();
    const visited = new Set();
    let fontsSure = true;

    const lookup = (object) => (object instanceof PDFRef ? context.lookup(object) : object);
    const dictOf = (object) => {
        const resolved = lookup(object);

        return resolved instanceof PDFDict ? resolved : null;
    };

    const notePicture = (ref, ctm) => {
        const key = ref.toString();

        if (! ctm) {
            pictures.set(key, null);

            return;
        }

        if (pictures.has(key) && pictures.get(key) === null) {
            return;
        }

        const width = Math.hypot(ctm[0], ctm[1]) / 72;
        const height = Math.hypot(ctm[2], ctm[3]) / 72;
        const before = pictures.get(key);
        pictures.set(key, { width: Math.max(width, before?.width ?? 0), height: Math.max(height, before?.height ?? 0) });
    };

    const noteText = (font, bytes) => {
        if (! font) {
            return;
        }

        let codes = fonts.get(font);

        if (! codes) {
            codes = new Set();
            fonts.set(font, codes);
        }

        // Kept as two-byte codes and as one-byte codes both: which one the font reads is the font's business.
        for (let i = 0; i < bytes.length; i++) {
            codes.add(bytes[i]);
        }

        for (let i = 0; i + 1 < bytes.length; i += 2) {
            codes.add(0x10000 + ((bytes[i] << 8) | bytes[i + 1]));
        }
    };

    // One content stream (its bytes), drawn with these resources and starting from this matrix (null: unmeasured).
    const run = (bytes, resources, ctm, depth) => {
        if (depth > 12) {
            fontsSure = false;

            return;
        }

        const stack = [];
        let state = { ctm, font: null };
        const saved = [];
        const resource = (kind, name) => (name instanceof PDFName ? lookup(dictOf(resources?.get(N(kind)))?.get(name)) : undefined);
        const resourceRef = (kind, name) => (name instanceof PDFName ? dictOf(resources?.get(N(kind)))?.get(name) : undefined);

        tokenize(bytes, (operand) => stack.push(operand), (operator) => {
            switch (operator) {
                case 'q':
                    saved.push(state);
                    state = { ...state };
                    break;
                case 'Q':
                    state = saved.pop() ?? state;
                    break;
                case 'cm':
                    if (state.ctm && stack.length >= 6) {
                        state.ctm = multiply(stack.slice(-6).map(Number), state.ctm);
                    }
                    break;
                case 'Tf': {
                    const name = stack.at(-2);
                    const ref = resourceRef('Font', name);
                    const font = lookup(ref);
                    state.font = font instanceof PDFDict ? font : null;

                    if (! state.font && name !== undefined) {
                        fontsSure = false;
                    }

                    // A Type 3 font's glyphs are drawings of their own, which may show text and pictures in turn.
                    if (state.font?.get(N('Subtype')) === N('Type3')) {
                        const procs = dictOf(state.font.get(N('CharProcs')));
                        const own = dictOf(state.font.get(N('Resources'))) ?? resources;

                        for (const proc of procs?.values() ?? []) {
                            visitStream(proc, own, null, depth + 1);
                        }
                    }
                    break;
                }
                case 'Tj':
                case "'":
                    noteText(state.font, stack.at(-1) instanceof Uint8Array ? stack.at(-1) : new Uint8Array());
                    break;
                case '"':
                    noteText(state.font, stack.at(-1) instanceof Uint8Array ? stack.at(-1) : new Uint8Array());
                    break;
                case 'TJ':
                    for (const part of Array.isArray(stack.at(-1)) ? stack.at(-1) : []) {
                        if (part instanceof Uint8Array) {
                            noteText(state.font, part);
                        }
                    }
                    break;
                case 'Do': {
                    const ref = resourceRef('XObject', stack.at(-1));
                    const object = lookup(ref);

                    if (object instanceof PDFStream) {
                        const subtype = object.dict.get(N('Subtype'));

                        if (subtype === N('Image') && ref instanceof PDFRef) {
                            notePicture(ref, state.ctm);
                        } else if (subtype === N('Form')) {
                            const matrix = numbersOf(object.dict.get(N('Matrix')));
                            const inner = state.ctm && matrix?.length === 6 ? multiply(matrix, state.ctm) : state.ctm;
                            visitStream(ref, dictOf(object.dict.get(N('Resources'))) ?? resources, inner, depth + 1);
                        }
                    }
                    break;
                }
                case 'gs': {
                    // A soft mask is drawn too: its pictures and text count, measured or not.
                    const mask = dictOf(dictOf(resource('ExtGState', stack.at(-1)))?.get(N('SMask')));
                    const group = mask?.get(N('G'));

                    if (group) {
                        visitStream(group, dictOf(lookup(group)?.dict?.get(N('Resources'))) ?? resources, null, depth + 1);
                    }
                    break;
                }
                case 'scn':
                case 'SCN': {
                    // A tiling pattern is a drawing repeated: what it shows counts, unmeasured.
                    const pattern = resourceRef('Pattern', stack.at(-1));
                    const object = lookup(pattern);

                    if (object instanceof PDFStream) {
                        visitStream(pattern, dictOf(object.dict.get(N('Resources'))) ?? resources, null, depth + 1);
                    }
                    break;
                }
            }

            stack.length = 0;
        });
    };

    const visitStream = (ref, resources, ctm, depth) => {
        const object = lookup(ref);

        if (! (object instanceof PDFStream)) {
            return;
        }

        // A form shown many times is read once for its text, but each time it is measured.
        const key = ref instanceof PDFRef ? ref.toString() : null;
        const seenKey = key && `${key}|${ctm ? ctm.map((n) => n.toFixed(2)).join(',') : '-'}`;

        if (seenKey && visited.has(seenKey)) {
            return;
        }

        if (seenKey) {
            visited.add(seenKey);
            visited.add(key);
        }

        try {
            run(bytesOf(object), resources, ctm, depth);
        } catch {
            fontsSure = false;
        }
    };

    for (const page of doc.getPages()) {
        const node = page.node;
        const resources = node.Resources();

        try {
            const contents = lookup(node.get(N('Contents')));
            const parts = contents instanceof PDFArray ? contents.asArray().map(lookup) : [contents];
            const bytes = join(parts.filter((part) => part instanceof PDFStream).map(bytesOf));
            run(bytes, resources, [1, 0, 0, 1, 0, 0], 0);
        } catch {
            fontsSure = false;
        }

        // What annotations show (a stamp, a signature, a filled-in field) counts too, unmeasured.
        const annots = lookup(node.get(N('Annots')));

        for (const annot of annots instanceof PDFArray ? annots.asArray() : []) {
            const appearances = dictOf(dictOf(annot)?.get(N('AP')));

            for (const appearance of appearances?.values() ?? []) {
                const resolved = lookup(appearance);
                const streams = resolved instanceof PDFStream ? [appearance] : resolved instanceof PDFDict ? resolved.values() : [];

                for (const stream of streams) {
                    visitStream(stream, dictOf(lookup(stream)?.dict?.get(N('Resources'))) ?? resources, null, 1);
                }
            }
        }

        await pause();
    }

    // Any drawing not reached from a page (a form a field may show, a template …) read on its own; one that shows
    // text without saying where its fonts are leaves the fonts whole.
    for (const [ref, object] of context.enumerateIndirectObjects()) {
        if (! (object instanceof PDFRawStream) || visited.has(ref.toString())) {
            continue;
        }

        const isForm = object.dict.get(N('Subtype')) === N('Form') || numberOf(object.dict.get(N('PatternType'))) === 1;

        if (! isForm) {
            continue;
        }

        const resources = dictOf(object.dict.get(N('Resources')));

        try {
            const bytes = bytesOf(object);

            if (! resources && hasOperator(bytes, 'Tf')) {
                fontsSure = false;
            } else {
                visitStream(ref, resources, null, 1);
            }
        } catch {
            fontsSure = false;
        }

        // Its pictures are counted unmeasured: seen on no page measured, they may be shown anywhere.
        for (const picture of dictOf(resources?.get(N('XObject')))?.values() ?? []) {
            if (picture instanceof PDFRef) {
                pictures.set(picture.toString(), null);
            }
        }
    }

    // A form's fields may be typed into later: their fonts keep every glyph.
    const acroForm = dictOf(doc.catalog.get(N('AcroForm')));
    const fieldFonts = dictOf(dictOf(acroForm?.get(N('DR')))?.get(N('Font')));

    for (const font of fieldFonts?.values() ?? []) {
        const resolved = dictOf(font);

        if (resolved) {
            fonts.set(resolved, null);
        }
    }

    return { pictures, fonts, fontsSure };
}

function bytesOf(stream) {
    return stream instanceof PDFRawStream ? decodePDFRawStream(stream).decode() : stream.getContents();
}

function join(parts) {
    const out = new Uint8Array(parts.reduce((sum, part) => sum + part.length + 1, 0));
    let at = 0;

    for (const part of parts) {
        out.set(part, at);
        at += part.length;
        out[at++] = 0x0a;
    }

    return out;
}

function multiply([a, b, c, d, e, f], [A, B, C, D, E, F]) {
    return [a * A + b * C, a * B + b * D, c * A + d * C, c * B + d * D, e * A + f * C + E, e * B + f * D + F];
}

const numberOf = (value) => (value instanceof PDFNumber ? value.asNumber() : 0);

function numbersOf(value) {
    return value instanceof PDFArray ? value.asArray().map((item) => (item instanceof PDFNumber ? item.asNumber() : 0)) : null;
}

function hasOperator(bytes, wanted) {
    let found = false;
    tokenize(bytes, () => {}, (operator) => (found ||= operator === wanted));

    return found;
}

const LATIN1 = new TextDecoder('latin1');
const WHITE = new Set([0x00, 0x09, 0x0a, 0x0c, 0x0d, 0x20]);
const DELIMITERS = new Set([0x28, 0x29, 0x3c, 0x3e, 0x5b, 0x5d, 0x7b, 0x7d, 0x2f, 0x25]);

// A content stream read token by token: operands (numbers, names as PDFName, strings as bytes, arrays as arrays,
// dictionaries skipped as null) handed to `operand`, each operator's name to `operator`. An inline picture's data
// (BI … ID … EI) is stepped over.
export function tokenize(bytes, operand, operator) {
    const length = bytes.length;
    let i = 0;
    const arrays = [];
    const emit = (value) => (arrays.length ? arrays.at(-1).push(value) : operand(value));

    while (i < length) {
        const byte = bytes[i];

        if (WHITE.has(byte)) {
            i++;
        } else if (byte === 0x25) {
            // A comment, to the end of its line.
            while (i < length && bytes[i] !== 0x0a && bytes[i] !== 0x0d) {
                i++;
            }
        } else if (byte === 0x28) {
            const [string, next] = literal(bytes, i);
            emit(string);
            i = next;
        } else if (byte === 0x3c && bytes[i + 1] === 0x3c) {
            // A dictionary (marked content's properties, an inline picture's): skipped whole.
            let depth = 0;

            while (i < length) {
                if (bytes[i] === 0x3c && bytes[i + 1] === 0x3c) {
                    depth++;
                    i += 2;
                } else if (bytes[i] === 0x3e && bytes[i + 1] === 0x3e) {
                    depth--;
                    i += 2;

                    if (! depth) {
                        break;
                    }
                } else if (bytes[i] === 0x28) {
                    i = literal(bytes, i)[1];
                } else {
                    i++;
                }
            }

            emit(null);
        } else if (byte === 0x3c) {
            const end = bytes.indexOf(0x3e, i);
            const hex = LATIN1.decode(bytes.subarray(i + 1, end < 0 ? length : end)).replace(/[^0-9a-fA-F]/g, '');
            const padded = hex.length % 2 ? `${hex}0` : hex;
            const string = new Uint8Array(padded.length / 2);

            for (let k = 0; k < string.length; k++) {
                string[k] = parseInt(padded.substr(k * 2, 2), 16);
            }

            emit(string);
            i = end < 0 ? length : end + 1;
        } else if (byte === 0x5b) {
            arrays.push([]);
            i++;
        } else if (byte === 0x5d) {
            const array = arrays.pop() ?? [];
            emit(array);
            i++;
        } else if (byte === 0x2f) {
            let end = i + 1;

            while (end < length && ! WHITE.has(bytes[end]) && ! DELIMITERS.has(bytes[end])) {
                end++;
            }

            emit(PDFName.of(String.fromCharCode(...bytes.subarray(i + 1, end)).replace(/#([0-9a-fA-F]{2})/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)))));
            i = end;
        } else {
            let end = i;

            while (end < length && ! WHITE.has(bytes[end]) && ! DELIMITERS.has(bytes[end])) {
                end++;
            }

            if (end === i) {
                // A stray delimiter (a lone ')', '>', '{' or '}'): stepped over.
                i++;
                continue;
            }

            const word = String.fromCharCode(...bytes.subarray(i, end));
            i = end;

            if (/^[+-]?(\d+\.?\d*|\.\d+)$/.test(word)) {
                emit(parseFloat(word));
            } else if (word === 'true' || word === 'false' || word === 'null') {
                emit(word === 'true');
            } else if (word === 'ID') {
                // An inline picture's data, up to "EI" standing on its own.
                i++;

                while (i < length && ! (bytes[i] === 0x45 && bytes[i + 1] === 0x49 && WHITE.has(bytes[i - 1]) && (i + 2 >= length || WHITE.has(bytes[i + 2]) || DELIMITERS.has(bytes[i + 2])))) {
                    i++;
                }

                i += 2;
                arrays.length = 0;
                operator('EI');
            } else {
                arrays.length = 0;
                operator(word);
            }
        }
    }
}

// A literal string "( … )" from `start`: its bytes, escapes undone, and where it ends.
function literal(bytes, start) {
    const out = [];
    let depth = 0;
    let i = start;

    while (i < bytes.length) {
        const byte = bytes[i++];

        if (byte === 0x28) {
            if (depth++) {
                out.push(byte);
            }
        } else if (byte === 0x29) {
            if (--depth === 0) {
                break;
            }
            out.push(byte);
        } else if (byte === 0x5c) {
            const next = bytes[i++];
            const escapes = { 0x6e: 0x0a, 0x72: 0x0d, 0x74: 0x09, 0x62: 0x08, 0x66: 0x0c };

            if (next in escapes) {
                out.push(escapes[next]);
            } else if (next >= 0x30 && next <= 0x37) {
                let value = next - 0x30;

                for (let k = 0; k < 2 && bytes[i] >= 0x30 && bytes[i] <= 0x37; k++) {
                    value = value * 8 + (bytes[i++] - 0x30);
                }

                out.push(value & 0xff);
            } else if (next === 0x0d) {
                if (bytes[i] === 0x0a) {
                    i++;
                }
            } else if (next !== 0x0a) {
                out.push(next);
            }
        } else {
            out.push(byte);
        }
    }

    return [Uint8Array.from(out), i];
}
