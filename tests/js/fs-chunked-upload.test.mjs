/**
 * This file is part of FSFramework
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * Unit tests for view/js/fs-chunked-upload.js. Run: node --test tests/js/
 * (no dependencies: node:test, and Blob/FormData from Node >= 20).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const FsChunkedUpload = require('../../view/js/fs-chunked-upload.js');

/**
 * A fake server with the behaviour of base/fs_chunked_upload.php: stores
 * chunks, answers the GET test with 200/404 and, when it has them all,
 * "assembles" the file and answers complete:true.
 */
function fakeServer({ failChunk = null, failStatus = 500, failTimes = Infinity } = {}) {
    const server = { posts: [], gets: [], assembled: 0, chunks: new Set(), inFlight: 0, maxInFlight: 0, failures: 0 };
    server.factory = () => {
        const xhr = {
            upload: {},
            headers: {},
            open(method, url) { this.method = method; this.url = url; },
            setRequestHeader(k, v) { this.headers[k] = v; },
            abort() { this.aborted = true; queueMicrotask(() => this.onabort && this.onabort()); },
            send(body) {
                server.inFlight++;
                server.maxInFlight = Math.max(server.maxInFlight, server.inFlight);
                setTimeout(() => {
                    server.inFlight--;
                    if (this.aborted) return;
                    if (this.method === 'GET') {
                        const n = Number(new URL(this.url, 'http://x').searchParams.get('resumableChunkNumber'));
                        server.gets.push(n);
                        this.status = server.chunks.has(n) ? 200 : 404;
                        this.responseText = '';
                        return this.onload();
                    }
                    const params = Object.fromEntries([...body.entries()].filter(([k]) => k !== 'file'));
                    const n = Number(params.resumableChunkNumber);
                    server.posts.push({ params, file: body.get('file'), headers: this.headers });
                    if (n === failChunk && server.failures < failTimes) {
                        server.failures++;
                        this.status = failStatus;
                        this.responseText = JSON.stringify({ success: false, message: 'chunk ' + n + ' failed' });
                        return this.onload();
                    }
                    server.chunks.add(n);
                    const total = Number(params.resumableTotalChunks);
                    const complete = server.chunks.size === total;
                    if (complete) server.assembled++;
                    this.status = 200;
                    this.responseText = JSON.stringify({ success: true, complete, chunk: n });
                    this.onload();
                }, 1);
            },
        };
        return xhr;
    };
    return server;
}

function blobFile(size, name = 'data.zip') {
    const blob = new Blob([new Uint8Array(size)]);
    blob.name = name;
    return blob;
}

function uploader(server, opts = {}) {
    return new FsChunkedUpload({
        target: 'index.php?page=x&action=chunk',
        chunkSize: 10,
        throttleProgressCallbacks: 0,
        chunkRetryInterval: 0,
        xhrFactory: server.factory,
        ...opts,
    });
}

function waitFor(up, event) {
    return new Promise((resolve) => up.on(event, (...args) => resolve(args)));
}

test('chunk layout matches Resumable.js: the last chunk takes the remainder', () => {
    const chunks = FsChunkedUpload.UploadFile.chunksFor(35, 10);
    assert.deepEqual(chunks.map((c) => [c.number, c.start, c.end]), [[1, 0, 10], [2, 10, 20], [3, 20, 35]]);
    assert.equal(FsChunkedUpload.UploadFile.chunksFor(5, 10).length, 1, 'a small file is one chunk');
    assert.equal(FsChunkedUpload.UploadFile.chunksFor(0, 10).length, 1, 'an empty file is one chunk');
});

test('uploads every chunk with the protocol parameters and reports the last response', async () => {
    const server = fakeServer();
    const up = uploader(server, { query: () => ({ codtarifa: 'DEF', _csrf_token: 'tok' }), headers: { 'X-CSRF-TOKEN': 'tok' } });
    const done = waitFor(up, 'fileSuccess');
    up.on('fileAdded', () => { up.upload(); });

    up.addFiles([blobFile(35, 'catalogo.json')]);
    const [file, text] = await done;

    assert.equal(server.posts.length, 3);
    const first = server.posts.find((p) => p.params.resumableChunkNumber === '1');
    assert.deepEqual(
        { ...first.params },
        {
            resumableChunkNumber: '1', resumableChunkSize: '10', resumableCurrentChunkSize: '10',
            resumableTotalSize: '35', resumableType: '', resumableIdentifier: '35-catalogojson',
            resumableFilename: 'catalogo.json', resumableRelativePath: 'catalogo.json', resumableTotalChunks: '3',
            codtarifa: 'DEF', _csrf_token: 'tok',
        },
    );
    assert.equal(first.file.size, 10);
    assert.equal(first.headers['X-CSRF-TOKEN'], 'tok');
    assert.equal(server.posts.find((p) => p.params.resumableChunkNumber === '3').file.size, 15);
    assert.equal(JSON.parse(text).complete, true);
    assert.equal(file.progress(), 1);
    assert.equal(server.assembled, 1);
});

test('the last chunk is sent alone, after the parallel ones: the server assembles once', async () => {
    const server = fakeServer();
    const up = uploader(server, { simultaneousUploads: 3 });
    const done = waitFor(up, 'fileSuccess');
    up.addFiles([blobFile(100)]);
    up.upload();
    await done;

    assert.equal(server.maxInFlight, 3, 'the other chunks go in parallel');
    assert.equal(server.posts.at(-1).params.resumableChunkNumber, '10', 'the last one goes last');
    assert.equal(server.assembled, 1);
});

test('testChunks skips the chunks the server already has, never the last one', async () => {
    const server = fakeServer();
    server.chunks.add(1).add(2).add(3);
    const up = uploader(server, { testChunks: true, simultaneousUploads: 1 });
    const done = waitFor(up, 'fileSuccess');
    up.addFiles([blobFile(35)]);
    up.upload();
    await done;

    assert.deepEqual(server.gets.sort(), [1, 2], 'the last chunk is not tested');
    assert.deepEqual(server.posts.map((p) => p.params.resumableChunkNumber), ['3'], 'it is always posted: it assembles the file');
    assert.equal(server.assembled, 1);
});

test('a last reply with complete:false is an error, and the next upload() sends everything again', async () => {
    const server = fakeServer();
    const up = uploader(server, { simultaneousUploads: 1 });
    up.addFiles([blobFile(35)]);
    // The server lost chunk 1 before the last one arrived: it cannot assemble.
    up.on('fileProgress', () => { if (server.posts.length === 2) server.chunks.delete(1); });
    const failed = waitFor(up, 'fileError');
    up.upload();
    const [file, text] = await failed;
    assert.equal(JSON.parse(text).success, false);
    assert.equal(file.error, true);

    const done = waitFor(up, 'fileSuccess');
    up.upload();
    await done;
    assert.deepEqual(server.posts.slice(3).map((p) => p.params.resumableChunkNumber), ['1', '2', '3']);
});

test('a permanent error fires fileError with the server response, without retrying', async () => {
    const server = fakeServer({ failChunk: 2, failStatus: 400 });
    const up = uploader(server, { simultaneousUploads: 1 });
    const failed = waitFor(up, 'fileError');
    up.addFiles([blobFile(35)]);
    up.upload();
    const [file, text] = await failed;

    assert.equal(JSON.parse(text).message, 'chunk 2 failed');
    assert.equal(server.posts.filter((p) => p.params.resumableChunkNumber === '2').length, 1);
    assert.equal(file.error, true);
    assert.ok(!server.posts.some((p) => p.params.resumableChunkNumber === '3'), 'the last chunk is never sent');
});

test('a transient error is retried, and upload() resumes a failed file from the missing chunks', async () => {
    const retried = fakeServer({ failChunk: 2, failStatus: 503, failTimes: 2 });
    const up1 = uploader(retried, { simultaneousUploads: 1 });
    const ok = waitFor(up1, 'fileSuccess');
    up1.addFiles([blobFile(35)]);
    up1.upload();
    await ok;
    assert.equal(retried.posts.filter((p) => p.params.resumableChunkNumber === '2').length, 3);

    const server = fakeServer({ failChunk: 2, failStatus: 400, failTimes: 1 });
    const up = uploader(server, { simultaneousUploads: 1 });
    const failed = waitFor(up, 'fileError');
    up.addFiles([blobFile(35)]);
    up.upload();
    await failed;

    const done = waitFor(up, 'fileSuccess');
    up.upload();
    await done;
    assert.deepEqual(server.posts.map((p) => p.params.resumableChunkNumber), ['1', '2', '2', '3'], 'chunk 1 is not sent twice');
});

test('validation: file type, size and maxFiles 1 replacing the previous file', () => {
    const server = fakeServer();
    const errors = [];
    const up = uploader(server, { fileType: ['zip'], maxFileSize: 50, maxFiles: 1 });
    up.on('fileTypeError', (f, msg) => errors.push(msg));
    up.on('fileSizeError', (f, msg) => errors.push(msg));

    up.addFiles([blobFile(10, 'notes.txt')]);
    up.addFiles([blobFile(60, 'big.zip')]);
    assert.equal(up.files.length, 0);
    assert.equal(errors.length, 2);

    up.addFiles([blobFile(10, 'a.ZIP')]);
    up.addFiles([blobFile(10, 'b.zip')]);
    assert.deepEqual(up.files.map((f) => f.fileName), ['b.zip']);

    // An invalid candidate does not displace the current file.
    up.addFiles([blobFile(10, 'c.txt')]);
    assert.deepEqual(up.files.map((f) => f.fileName), ['b.zip']);
});

test('a file with the same identifier as one already queued is skipped', () => {
    const up = uploader(fakeServer());
    up.addFiles([blobFile(10, 'a.zip')]);
    up.addFiles([blobFile(10, 'a.zip')]);
    up.addFiles([blobFile(11, 'a.zip')]);
    assert.deepEqual(up.files.map((f) => f.size), [10, 11]);
});

test('abort during a retry wait sends nothing more, and a resumed run is the only one left', async () => {
    const server = fakeServer({ failChunk: 1, failStatus: 503, failTimes: 1 });
    const up = uploader(server, { simultaneousUploads: 1, chunkRetryInterval: 30 });
    let successes = 0;
    up.on('fileSuccess', () => { successes++; });
    up.addFiles([blobFile(25)]);
    up.upload();
    await new Promise((r) => setTimeout(r, 10)); // chunk 1 failed, its retry is waiting
    up.files[0].abort();
    await new Promise((r) => setTimeout(r, 50)); // the old timer fires: nothing sent
    assert.equal(server.posts.length, 1);

    const done = waitFor(up, 'fileSuccess');
    up.upload();
    await done;
    await new Promise((r) => setTimeout(r, 50));
    assert.equal(successes, 1);
    assert.equal(server.assembled, 1);
});

test('complete fires even if a listener removes the finished file', async () => {
    const up = uploader(fakeServer());
    up.addFiles([blobFile(10, 'one.zip')]);
    let completed = 0;
    up.on('fileSuccess', (f) => up.removeFile(f));
    up.on('complete', () => { completed++; });
    await up.upload();

    assert.equal(completed, 1);
});

test('fileAdded returning false rejects the file; cancel() aborts and forgets', async () => {
    const server = fakeServer();
    const up = uploader(server);
    up.on('fileAdded', (f) => f.fileName !== 'no.zip');
    up.addFiles([blobFile(10, 'no.zip')]);
    assert.equal(up.files.length, 0);

    up.addFiles([blobFile(100, 'yes.zip')]);
    let succeeded = false;
    up.on('fileSuccess', () => { succeeded = true; });
    let completed = false;
    up.on('complete', () => { completed = true; });
    up.upload();
    up.cancel();
    await new Promise((r) => setTimeout(r, 20));

    assert.equal(up.files.length, 0);
    assert.equal(succeeded, false);
    assert.equal(completed, false);
    assert.equal(server.assembled, 0);
});
