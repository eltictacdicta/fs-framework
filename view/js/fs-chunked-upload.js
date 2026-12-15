/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * FsChunkedUpload: client for chunked uploads, no dependencies.
 *
 * Speaks the protocol of base/fs_chunked_upload.php (the one Resumable.js
 * defined): one multipart POST per chunk, the bytes in the `file` field plus
 * resumableChunkNumber (1-based), resumableTotalChunks, resumableIdentifier,
 * resumableFilename, resumableTotalSize... and, with testChunks, a GET with
 * the same parameters first (200 = the server already has that chunk).
 *
 * It mirrors the part of the Resumable.js API the framework used, so a page
 * switches by replacing `new Resumable(` with `new FsChunkedUpload(`:
 *
 *   const up = new FsChunkedUpload({ target, chunkSize, simultaneousUploads,
 *       testChunks, fileType: ['zip'], maxFiles: 1, maxFileSize, query, headers });
 *   up.assignBrowse(button); up.assignDrop(zone);
 *   up.on('fileAdded', (file) => { up.upload(); });   // return false to reject
 *   up.on('fileProgress', (file) => file.progress());  // 0..1
 *   up.on('fileSuccess', (file, responseText) => {});  // response of the last chunk
 *   up.on('fileError', (file, responseText) => {});
 *
 * Unlike Resumable.js, the last chunk is always sent alone, after every other
 * chunk succeeded: the server assembles the file when it sees all chunks, so
 * with parallel uploads two requests could otherwise both assemble it.
 *
 * Loaded as a classic script (view/js/fs-chunked-upload.js) it defines
 * window.FsChunkedUpload.
 */
(function (global) {
    'use strict';

    /** Statuses that a retry cannot fix (same list as Resumable.js, plus 403). */
    var PERMANENT_ERRORS = [400, 403, 404, 409, 415, 500, 501];

    var DEFAULTS = {
        target: '',
        chunkSize: 1024 * 1024,
        simultaneousUploads: 3,
        testChunks: false,
        fileParameterName: 'file',
        fileType: [],
        maxFiles: undefined,
        maxFileSize: undefined,
        query: {},
        headers: {},
        withCredentials: false,
        maxChunkRetries: 3,
        chunkRetryInterval: 1000,
        throttleProgressCallbacks: 0.5,
        xhrFactory: null
    };

    function resolve(value, args) {
        return typeof value === 'function' ? value.apply(null, args) : value;
    }

    function extensionOf(name) {
        var dot = name.lastIndexOf('.');
        return dot < 0 ? '' : name.slice(dot + 1).toLowerCase();
    }

    /**
     * Rejection reason: a real Error carrying the transport details the
     * handler reads (status, text, fatal, aborted).
     */
    function uploadError(details) {
        var err = new Error(details.aborted ? 'Subida cancelada' : 'Fallo en la subida (HTTP ' + details.status + ')');
        err.status = details.status;
        err.text = details.text;
        err.fatal = !!details.fatal;
        err.aborted = !!details.aborted;
        return err;
    }

    function sleep(ms) {
        return new Promise(function (r) { setTimeout(r, ms); });
    }

    /**
     * One file being uploaded. Same members as a ResumableFile where the
     * callers read them: fileName, size, file, uniqueIdentifier, progress().
     */
    function UploadFile(owner, file) {
        this.owner = owner;
        this.file = file;
        this.fileName = file.name || file.fileName || 'file';
        this.size = file.size;
        this.relativePath = file.webkitRelativePath || file.relativePath || this.fileName;
        this.uniqueIdentifier = this.size + '-' + this.relativePath.replace(/[^0-9a-zA-Z_-]/g, '');
        this.chunks = UploadFile.chunksFor(this.size, owner.opts.chunkSize);
        this.complete = false;
        this.uploading = false;
        this.error = false;
        this._xhrs = [];
        this._aborted = false;
        this._run = 0;
    }

    /**
     * Chunk layout of Resumable.js: floor(size / chunkSize) chunks (at least
     * one), the last one taking the remainder.
     */
    UploadFile.chunksFor = function (size, chunkSize) {
        var count = Math.max(Math.floor(size / chunkSize), 1);
        var chunks = [];
        for (var i = 0; i < count; i++) {
            var start = i * chunkSize;
            var end = i === count - 1 ? size : Math.min(size, start + chunkSize);
            chunks.push({ number: i + 1, start: start, end: end, loaded: 0, done: false });
        }
        return chunks;
    };

    /** Uploaded fraction, 0..1. */
    UploadFile.prototype.progress = function () {
        if (this.complete) {
            return 1;
        }
        if (this.size === 0) {
            return 0;
        }
        var loaded = 0;
        for (var i = 0; i < this.chunks.length; i++) {
            var c = this.chunks[i];
            loaded += c.done ? c.end - c.start : Math.min(c.loaded, c.end - c.start);
        }
        return Math.min(loaded / this.size, 1);
    };

    UploadFile.prototype.isComplete = function () {
        return this.complete;
    };

    UploadFile.prototype.isUploading = function () {
        return this.uploading;
    };

    /** Aborts the requests in flight; the file can be uploaded again later. */
    UploadFile.prototype.abort = function () {
        this._aborted = true;
        this._xhrs.slice().forEach(function (xhr) { xhr.abort(); });
        this._xhrs = [];
        this.uploading = false;
    };

    UploadFile.prototype.cancel = function () {
        this.abort();
        this.owner.removeFile(this);
    };

    function FsChunkedUpload(opts) {
        if (!(this instanceof FsChunkedUpload)) {
            return new FsChunkedUpload(opts);
        }
        this.opts = {};
        var key;
        for (key in DEFAULTS) {
            this.opts[key] = DEFAULTS[key];
        }
        for (key in (opts || {})) {
            this.opts[key] = opts[key];
        }
        this.files = [];
        this.support = FsChunkedUpload.isSupported();
        this._listeners = {};
        this._lastProgress = 0;
    }

    FsChunkedUpload.isSupported = function () {
        return typeof Blob !== 'undefined'
            && typeof FormData !== 'undefined'
            && typeof Blob.prototype.slice === 'function'
            && (typeof XMLHttpRequest !== 'undefined');
    };

    FsChunkedUpload.UploadFile = UploadFile;

    FsChunkedUpload.prototype.on = function (event, callback) {
        (this._listeners[event] = this._listeners[event] || []).push(callback);
        return this;
    };

    /** Calls the listeners; false when one of them returned false. */
    FsChunkedUpload.prototype.fire = function (event) {
        var args = Array.prototype.slice.call(arguments, 1);
        var keep = true;
        (this._listeners[event] || []).forEach(function (cb) {
            if (cb.apply(null, args) === false) {
                keep = false;
            }
        });
        if (event !== 'catchAll') {
            (this._listeners.catchAll || []).forEach(function (cb) { cb.apply(null, [event].concat(args)); });
        }
        return keep;
    };

    FsChunkedUpload.prototype._hasListeners = function (event) {
        return (this._listeners[event] || []).length > 0;
    };

    /** Adds files (FileList or array). Validation errors fire events, or alert like Resumable.js did. */
    FsChunkedUpload.prototype.addFiles = function (fileList) {
        var self = this;
        var incoming = Array.prototype.slice.call(fileList || []);
        var types = (self.opts.fileType || []).map(function (t) { return String(t).toLowerCase(); });
        var maxFiles = self.opts.maxFiles;

        // Type and size first: a rejected file never displaces the current one.
        var valid = incoming.filter(function (file) {
            var name = file.name || file.fileName || '';
            if (types.length > 0 && types.indexOf(extensionOf(name)) < 0) {
                self._report('fileTypeError', [file],
                    name + ': tipo de archivo no permitido. Tipos admitidos: ' + types.join(', ') + '.');
                return false;
            }
            if (self.opts.maxFileSize !== undefined && file.size > self.opts.maxFileSize) {
                self._report('fileSizeError', [file],
                    name + ' es demasiado grande: el máximo es ' + Math.round(self.opts.maxFileSize / 1048576) + ' MB.');
                return false;
            }
            return true;
        });
        if (valid.length === 0) {
            return [];
        }

        if (maxFiles !== undefined && maxFiles !== null) {
            if (maxFiles === 1 && valid.length === 1 && self.files.length === 1) {
                self.removeFile(self.files[0]);
            } else if (self.files.length + valid.length > maxFiles) {
                self._report('maxFilesError', [valid],
                    'Solo se pueden subir ' + maxFiles + ' archivo' + (maxFiles === 1 ? '' : 's') + ' a la vez.');
                return [];
            }
        }

        var added = [];
        valid.forEach(function (file) {
            var upload = new UploadFile(self, file);
            // Same name, path and size = same identifier: the server would mix
            // their chunks. Skipped, as Resumable.js did.
            var duplicate = self.files.some(function (f) { return f.uniqueIdentifier === upload.uniqueIdentifier; });
            if (duplicate) {
                return;
            }
            self.files.push(upload);
            if (self.fire('fileAdded', upload) === false) {
                self.removeFile(upload);
                return;
            }
            added.push(upload);
        });
        if (added.length > 0) {
            self.fire('filesAdded', added);
        }
        return added;
    };

    FsChunkedUpload.prototype.addFile = function (file) {
        return this.addFiles([file]);
    };

    FsChunkedUpload.prototype._report = function (event, args, message) {
        if (this._hasListeners(event)) {
            this.fire.apply(this, [event].concat(args).concat([message]));
        } else if (typeof global.alert === 'function') {
            global.alert(message);
        }
    };

    FsChunkedUpload.prototype.removeFile = function (file) {
        var i = this.files.indexOf(file);
        if (i >= 0) {
            this.files.splice(i, 1);
        }
        file._aborted = true;
        file._xhrs.slice().forEach(function (xhr) { xhr.abort(); });
        file._xhrs = [];
        file.uploading = false;
    };

    /** Cancels every upload and forgets the files (Resumable.js cancel()). */
    FsChunkedUpload.prototype.cancel = function () {
        var self = this;
        self.files.slice().forEach(function (f) { self.removeFile(f); });
        self.fire('cancel');
    };

    FsChunkedUpload.prototype.isUploading = function () {
        return this.files.some(function (f) { return f.uploading; });
    };

    FsChunkedUpload.prototype.progress = function () {
        var total = 0;
        var loaded = 0;
        this.files.forEach(function (f) {
            total += f.size;
            loaded += f.size * f.progress();
        });
        return total > 0 ? loaded / total : 0;
    };

    /**
     * Starts (or resumes, after an error) every file not complete yet.
     * Returns a promise that settles when they finish; events are the API.
     */
    FsChunkedUpload.prototype.upload = function () {
        var self = this;
        var pending = self.files.filter(function (f) { return !f.complete && !f.uploading; });
        if (pending.length === 0) {
            return Promise.resolve();
        }
        self.fire('uploadStart');
        return Promise.all(pending.map(function (f) { return self._uploadFile(f); })).then(function () {
            var settled = function (f) { return f.complete || f.error; };
            // `some`: after cancel() nothing finished, so there is nothing to announce.
            if (!self.isUploading() && pending.some(settled) && self.files.every(settled)) {
                self.fire('complete');
            }
        });
    };

    FsChunkedUpload.prototype._uploadFile = function (file) {
        var self = this;
        file.uploading = true;
        file.error = false;
        file._aborted = false;
        // One generation per run: timers and responses of an aborted run must
        // not touch the file once a new run started.
        var run = ++file._run;
        var alive = function () { return !file._aborted && file._run === run; };

        var chunks = file.chunks;
        var last = chunks[chunks.length - 1];
        var others = chunks.slice(0, -1).filter(function (c) { return !c.done; });
        var lastText = '';

        function worker() {
            var next = others.shift();
            if (!next || !alive()) {
                return Promise.resolve();
            }
            return self._sendChunk(file, next, alive, true).then(worker);
        }

        var workers = [];
        var n = Math.max(1, Math.min(self.opts.simultaneousUploads || 1, others.length));
        for (var i = 0; i < n; i++) {
            workers.push(worker());
        }

        return Promise.all(workers)
            .then(function () {
                if (!alive()) {
                    return null;
                }
                // Alone and last, and never skipped by a test GET: only this
                // request assembles the file.
                return self._sendChunk(file, last, alive, false).then(function (text) { lastText = text; });
            })
            .then(function () {
                if (!alive()) {
                    return;
                }
                if (assemblyNotConfirmed(lastText)) {
                    // E.g. the reply to an assembling request was lost and the
                    // retry found no chunks left: upload it all again.
                    chunks.forEach(function (c) { c.done = false; c.loaded = 0; });
                    throw uploadError({
                        status: 200,
                        fatal: true,
                        text: JSON.stringify({ success: false, error: 'El servidor no confirmó el archivo completo. Vuelve a subirlo.' })
                    });
                }
                file.uploading = false;
                file.complete = true;
                self._progress(file, true);
                self.fire('fileSuccess', file, lastText);
            })
            .catch(function (err) {
                if (!alive()) {
                    return;
                }
                file.abort();
                file.error = true;
                self.fire('fileError', file, err.text !== undefined ? err.text : String(err.message || err));
                self.fire('error', err.text, file);
            });
    };

    /** Parameters of one chunk, as Resumable.js named them. */
    FsChunkedUpload.prototype._params = function (file, chunk) {
        var params = {
            resumableChunkNumber: chunk.number,
            resumableChunkSize: this.opts.chunkSize,
            resumableCurrentChunkSize: chunk.end - chunk.start,
            resumableTotalSize: file.size,
            resumableType: file.file.type || '',
            resumableIdentifier: file.uniqueIdentifier,
            resumableFilename: file.fileName,
            resumableRelativePath: file.relativePath,
            resumableTotalChunks: file.chunks.length
        };
        var extra = resolve(this.opts.query, [file, chunk]) || {};
        for (var k in extra) {
            params[k] = extra[k];
        }
        return params;
    };

    FsChunkedUpload.prototype._xhr = function () {
        return this.opts.xhrFactory ? this.opts.xhrFactory() : new XMLHttpRequest();
    };

    /**
     * One request. Resolves {status, text}; rejects {status: 0} on a network
     * failure or abort.
     */
    FsChunkedUpload.prototype._request = function (file, method, url, body, onProgress) {
        var self = this;
        return new Promise(function (resolveRequest, reject) {
            var xhr = self._xhr();
            file._xhrs.push(xhr);
            var done = function () {
                var i = file._xhrs.indexOf(xhr);
                if (i >= 0) {
                    file._xhrs.splice(i, 1);
                }
            };
            xhr.open(method, url, true);
            xhr.withCredentials = !!self.opts.withCredentials;
            var headers = resolve(self.opts.headers, [file]) || {};
            for (var h in headers) {
                if (headers[h] !== undefined && headers[h] !== null && headers[h] !== '') {
                    xhr.setRequestHeader(h, headers[h]);
                }
            }
            if (onProgress && xhr.upload) {
                xhr.upload.onprogress = function (e) { onProgress(e.loaded); };
            }
            xhr.onload = function () {
                done();
                resolveRequest({ status: xhr.status, text: xhr.responseText || '' });
            };
            xhr.onerror = xhr.onabort = xhr.ontimeout = function () {
                done();
                reject(uploadError({ status: 0, text: '', aborted: file._aborted }));
            };
            xhr.send(body);
        });
    };

    FsChunkedUpload.prototype._sendChunk = function (file, chunk, alive, testable) {
        var self = this;
        var params = self._params(file, chunk);
        var attempt = 0;
        var stopped = function () { return Promise.reject(uploadError({ status: 0, text: '', aborted: true })); };

        function testThenSend() {
            if (!self.opts.testChunks || !testable) {
                return send();
            }
            var sep = self.opts.target.indexOf('?') < 0 ? '?' : '&';
            var qs = Object.keys(params).map(function (k) {
                return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
            }).join('&');
            return self._request(file, 'GET', self.opts.target + sep + qs, null, null).then(function (res) {
                if (res.status === 200) {
                    chunk.done = true;
                    self._progress(file);
                    return res.text;
                }
                return send();
            }, function () {
                return send();
            });
        }

        function send() {
            // Cancelled meanwhile (test GET fallback, retry timer): no new request.
            if (!alive()) {
                return stopped();
            }
            var form = new FormData();
            for (var k in params) {
                form.append(k, params[k]);
            }
            form.append(self.opts.fileParameterName, file.file.slice(chunk.start, chunk.end), file.fileName);
            chunk.loaded = 0;
            return self._request(file, 'POST', self.opts.target, form, function (loaded) {
                chunk.loaded = loaded;
                self._progress(file);
            }).then(function (res) {
                if (res.status >= 200 && res.status < 300) {
                    chunk.done = true;
                    self._progress(file);
                    return res.text;
                }
                return retryOrFail(res);
            }, retryOrFail);
        }

        function retryOrFail(res) {
            if (!alive()) {
                return stopped();
            }
            var permanent = PERMANENT_ERRORS.indexOf(res.status) >= 0;
            if (!permanent && attempt < self.opts.maxChunkRetries) {
                attempt++;
                chunk.loaded = 0;
                return sleep(self.opts.chunkRetryInterval).then(send);
            }
            throw uploadError({ status: res.status, text: res.text, fatal: true });
        }

        return testThenSend();
    };

    /** A JSON reply that says the file is not assembled (complete:false). */
    function assemblyNotConfirmed(text) {
        try {
            var data = JSON.parse(text);
            return !!data && typeof data === 'object' && data.complete === false;
        } catch (e) {
            // Not JSON (e.g. an HTML error page): it says nothing about
            // assembly, so the reply is not a "not assembled" signal.
            return false;
        }
    }

    FsChunkedUpload.prototype._progress = function (file, force) {
        var now = Date.now();
        var wait = (this.opts.throttleProgressCallbacks || 0) * 1000;
        if (!force && now - this._lastProgress < wait) {
            return;
        }
        this._lastProgress = now;
        this.fire('fileProgress', file);
        this.fire('progress');
    };

    /**
     * Opens a file picker when `el` is clicked; an <input type="file"> is used
     * as is. The generated input lives in <body>, not inside `el`, so its click
     * never bubbles back to `el`.
     */
    FsChunkedUpload.prototype.assignBrowse = function (el, isDirectory) {
        var self = this;
        var nodes = el && el.length !== undefined && !el.tagName ? Array.prototype.slice.call(el) : [el];
        nodes.forEach(function (node) {
            if (!node) {
                return;
            }
            var input;
            if (node.tagName === 'INPUT' && node.type === 'file') {
                input = node;
            } else {
                input = document.createElement('input');
                input.type = 'file';
                input.style.display = 'none';
                document.body.appendChild(input);
                node.addEventListener('click', function (e) {
                    e.preventDefault();
                    input.click();
                });
            }
            var types = self.opts.fileType || [];
            if (types.length > 0 && !input.getAttribute('accept')) {
                input.setAttribute('accept', types.map(function (t) { return '.' + t; }).join(','));
            }
            if (self.opts.maxFiles !== 1) {
                input.multiple = true;
            }
            if (isDirectory) {
                input.setAttribute('webkitdirectory', 'webkitdirectory');
            }
            input.addEventListener('change', function () {
                self.addFiles(input.files);
                // The same file can be picked again (e.g. after an error).
                input.value = '';
            });
        });
    };

    FsChunkedUpload.prototype.assignDrop = function (el) {
        var self = this;
        var nodes = el && el.length !== undefined && !el.tagName ? Array.prototype.slice.call(el) : [el];
        nodes.forEach(function (node) {
            if (!node) {
                return;
            }
            node.addEventListener('dragover', function (e) { e.preventDefault(); });
            node.addEventListener('dragenter', function (e) { e.preventDefault(); });
            node.addEventListener('drop', function (e) {
                e.preventDefault();
                if (e.dataTransfer && e.dataTransfer.files) {
                    self.addFiles(e.dataTransfer.files);
                }
            });
        });
    };

    global.FsChunkedUpload = FsChunkedUpload;
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = FsChunkedUpload;
    }
})(typeof window !== 'undefined' ? window : globalThis);
