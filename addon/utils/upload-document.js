/**
 * Post one file to the Rentals API as multipart form data. The console's fetch service always
 * sends JSON, so the request is made here, with the same authorisation headers and without
 * the JSON content type (the browser sets the multipart boundary itself).
 *
 * @param {FetchService} fetchService the console's fetch service
 * @param {String} path e.g. `rentals/{id}/photos`
 * @param {File} file
 * @param {Object} [fields] other form fields
 * @param {Function} [send] the request function, `window.fetch` by default
 * @returns {Promise<Object>} the decoded JSON answer
 */
export async function postFile(fetchService, path, file, fields = {}, send = (...args) => window.fetch(...args)) {
    const headers = { ...fetchService.getHeaders() };
    delete headers['Content-Type'];

    const body = new FormData();
    body.append('file', file);
    for (const [key, value] of Object.entries(fields)) {
        if (value !== null && value !== undefined && value !== '') {
            body.append(key, value);
        }
    }

    const url = [fetchService.host, 'rentals/int/v1', path].filter(Boolean).join('/');
    const response = await send(url, { method: 'POST', headers, body, credentials: fetchService.credentials, mode: 'cors' });
    const json = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(json?.errors?.[0] ?? json?.error ?? json?.message ?? (response.statusText || 'Upload failed.'));
    }

    return json;
}

/**
 * Upload one scan to a renter profile.
 *
 * @param {FetchService} fetchService the console's fetch service
 * @param {String} profileId
 * @param {File} file
 * @param {String} label licence_front, licence_back, id_document or other
 * @param {Function} [send] the request function, `window.fetch` by default
 * @returns {Promise<Object>} the stored document's summary
 */
export default async function uploadDocument(fetchService, profileId, file, label, send) {
    const json = await postFile(fetchService, `renter-profiles/${profileId}/documents`, file, { label }, send);

    return json.document;
}
