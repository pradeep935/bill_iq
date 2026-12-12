import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeAxiosError } from '../../resources/js/Support/errorMessages.js';

const reject = async (response) => {
    try {
        await normalizeAxiosError({ response, message: 'Request failed with status code ' + response.status });
    } catch (error) {
        return error.response.data;
    }
};

test('an HTML error page is not turned into one entry per letter', async () => {
    const data = await reject({ status: 500, data: '<!DOCTYPE html><title>Server Error</title>' });
    assert.equal(Object.keys(data).includes('0'), false);
    assert.equal(typeof data.message, 'string');
});

test('an expired session (419) gets a plain message', async () => {
    const data = await reject({ status: 419, data: '<!DOCTYPE html><title>Page Expired</title>' });
    assert.equal(data.message, 'Your session has expired. Reload the page and log in again.');
});

test('validation errors keep working', async () => {
    const data = await reject({ status: 422, data: { message: 'Invalid', errors: { name: ['The name field is required.'] } } });
    assert.equal(data.message, 'Please check name.');
    assert.deepEqual(data.readable_errors, ['Please check name.']);
});
