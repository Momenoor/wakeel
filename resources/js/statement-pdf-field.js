// The StatementPdf form field (App\Filament\Forms\Components\StatementPdf), loaded by Alpine when the field is on the
// page: a bank statement's words and where each stands, as JSON — of each page a list of
// [left, width, down, size, right to left, text]. The file itself, and its password, stay in the browser.
import { Util } from 'pdfjs-dist';
import { loadDocument } from './pdf-signer/render.js';

const round = (number) => Math.round(number * 10) / 10;

export async function wordsOf(page) {
    const viewport = page.getViewport({ scale: 1 });
    const { items } = await page.getTextContent();

    return items.filter((item) => item.str?.trim()).map((item) => {
        const [, , c, d, left, down] = Util.transform(viewport.transform, item.transform);
        // Arabic kept as joined shapes, back to its letters.
        const text = item.str.trim().replace(/[ﭐ-﷿ﹰ-ﻼ]+/g, (shapes) => shapes.normalize('NFKC'));

        return [round(left), round(item.width), round(down), round(Math.hypot(c, d)), item.dir === 'rtl' ? 1 : 0, text];
    });
}

export default function statementPdfField({ state, messages }) {
    return {
        state,
        password: '',
        locked: false,
        failed: false,
        message: '',

        choose() {
            this.password = '';
            this.locked = false;

            return this.read();
        },

        async read() {
            const file = this.$refs.file.files[0];
            this.state = null;
            this.message = '';
            this.failed = false;

            if (! file) {
                return;
            }

            try {
                const doc = await loadDocument(new Uint8Array(await file.arrayBuffer()), this.password ? { password: this.password } : {});
                const pages = [];

                for (let number = 1; number <= doc.numPages; number++) {
                    pages.push(await wordsOf(await doc.getPage(number)));
                }

                await doc.loadingTask.destroy();
                this.locked = false;

                if (pages.every((words) => words.length === 0)) {
                    this.fail(messages.picture);

                    return;
                }

                this.state = JSON.stringify(pages);
                const rows = pages.reduce((count, words) => count + new Set(words.map((word) => Math.round(word[2]))).size, 0);
                this.message = messages.read.replace(':pages', pages.length).replace(':rows', rows);
            } catch (error) {
                if (error?.name === 'PasswordException') {
                    this.fail(this.password ? messages.wrong : messages.password);
                    this.locked = true;
                } else {
                    this.fail(messages.failed);
                }
            }
        },

        fail(message) {
            this.failed = true;
            this.message = message;
        },
    };
}
