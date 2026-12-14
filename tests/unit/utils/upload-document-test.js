import { module, test } from 'qunit';
import uploadDocument, { postFile } from '@fleetbase/rentals-engine/utils/upload-document';
import { formatSize } from '@fleetbase/rentals-engine/components/rental/renter-documents';

const fetchService = {
    host: 'https://api.example.test',
    credentials: 'include',
    getHeaders() {
        return { Authorization: 'Bearer test', 'Content-Type': 'application/json' };
    },
};

const response = (ok, json, statusText = 'Bad Request') => ({
    ok,
    statusText,
    async json() {
        if (json instanceof Error) {
            throw json;
        }
        return json;
    },
});

module('Unit | Utility | upload-document', function () {
    test('a scan is posted as a form, with the console headers but no JSON content type', async function (assert) {
        const calls = [];
        const file = new File(['png'], 'licence.png', { type: 'image/png' });
        const document = await uploadDocument(fetchService, 'p1', file, 'licence_front', async (...args) => {
            calls.push(args);
            return response(true, { document: { id: 'd1' } });
        });

        assert.deepEqual(document, { id: 'd1' });
        const [url, options] = calls[0];
        assert.strictEqual(url, 'https://api.example.test/rentals/int/v1/renter-profiles/p1/documents');
        assert.strictEqual(options.method, 'POST');
        assert.deepEqual(options.headers, { Authorization: 'Bearer test' });
        assert.strictEqual(options.credentials, 'include');
        assert.strictEqual(options.body.get('file').name, 'licence.png');
        assert.strictEqual(options.body.get('label'), 'licence_front');
    });

    test('a refused upload rejects with the server message', async function (assert) {
        const file = new File(['x'], 'notes.exe');

        await assert.rejects(
            uploadDocument(fetchService, 'p1', file, null, async () => response(false, { errors: ['The file must be an image or a PDF.'] })),
            /The file must be an image or a PDF\./
        );
        await assert.rejects(
            uploadDocument(fetchService, 'p1', file, null, async () => response(false, new Error('not json'), 'Payload Too Large')),
            /Payload Too Large/
        );
    });

    test('any file can be posted to a Rentals path, with empty fields left out', async function (assert) {
        const calls = [];
        const file = new File(['jpg'], 'dent.jpg', { type: 'image/jpeg' });
        const json = await postFile(fetchService, 'rentals/r1/photos', file, { caption: '', kind: 'damage', note: null }, async (...args) => {
            calls.push(args);
            return response(true, { photo: { uuid: 'f1' } });
        });

        assert.deepEqual(json, { photo: { uuid: 'f1' } });
        assert.strictEqual(calls[0][0], 'https://api.example.test/rentals/int/v1/rentals/r1/photos');
        assert.deepEqual([...calls[0][1].body.keys()], ['file', 'kind']);
        await assert.rejects(
            postFile(fetchService, 'x', file, {}, async () => response(false, {}, '')),
            /Upload failed\./
        );
    });

    test('sizes read as bytes, kilobytes or megabytes', function (assert) {
        assert.strictEqual(formatSize(512), '512 B');
        assert.strictEqual(formatSize(2048), '2 KB');
        assert.strictEqual(formatSize(3.5 * 1024 * 1024), '3.5 MB');
        assert.strictEqual(formatSize(null), '0 B');
    });
});
