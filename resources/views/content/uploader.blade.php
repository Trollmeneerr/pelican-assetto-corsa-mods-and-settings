{{--
    Upload box. Plain Alpine on purpose: Filament's FileUpload goes through Livewire's temporary uploads,
    which can't take folders or multi-GB packs. Files go to the plugin's chunked JSON endpoints instead,
    and the Livewire page takes over (trackJob) once the upload is on the panel.
--}}
@once
<script>
window.acmUploader = function (cfg) {
    const CHUNK = 4 * 1024 * 1024;   // the panel's PHP accepts 8 MB request bodies
    const PARALLEL = 4;
    const ARCHIVE = /\.(zip|7z|rar|tar|tar\.gz|tgz)$/i;
    const JUNK = /(^|\/)(\.DS_Store|Thumbs\.db|desktop\.ini|__MACOSX(\/.*)?)$/i;
    const human = (b) => b >= 1073741824 ? (b / 1073741824).toFixed(1) + ' GB' : Math.max(1, Math.round(b / 1048576)) + ' MB';
    const uid = () => (crypto.randomUUID ? crypto.randomUUID() : (Date.now().toString(16) + Math.random().toString(16).slice(2)));

    async function call(method, path, body, isBlob) {
        for (let attempt = 0; ; attempt++) {
            let res;
            try {
                res = await fetch(cfg.base + path, {
                    method: method,
                    credentials: 'same-origin',
                    headers: Object.assign({ 'X-CSRF-TOKEN': cfg.csrf, 'Accept': 'application/json' },
                        body ? { 'Content-Type': isBlob ? 'application/octet-stream' : 'application/json' } : {}),
                    body: body ? (isBlob ? body : JSON.stringify(body)) : undefined,
                });
            } catch (e) {
                if (attempt < 3) { await new Promise(r => setTimeout(r, 1500 * (attempt + 1))); continue; }
                throw new Error('Network error while uploading. Check your connection and try again.');
            }
            if (res.status >= 500 && res.status !== 507 && attempt < 3) { await new Promise(r => setTimeout(r, 1500 * (attempt + 1))); continue; }
            const text = await res.text();
            let data = {};
            try { data = JSON.parse(text); } catch (e) {}
            if (!res.ok) throw new Error(data.message || ('Upload failed (HTTP ' + res.status + ')'));
            return data;
        }
    }

    function readAll(reader) {
        return new Promise((resolve, reject) => {
            const all = [];
            const next = () => reader.readEntries(batch => { if (!batch.length) resolve(all); else { all.push(...batch); next(); } }, reject);
            next();
        });
    }
    const fileOf = (entry) => new Promise((resolve, reject) => entry.file(resolve, reject));
    async function walk(dir, prefix, out) {
        for (const e of await readAll(dir.createReader())) {
            if (e.isDirectory) await walk(e, prefix + e.name + '/', out);
            else out.push({ file: await fileOf(e), path: prefix + e.name });
        }
    }

    return {
        over: false,
        uploads: [],

        busy() { return this.uploads.some(u => !u.done && !u.error); },

        async drop(e) {
            this.over = false;
            const items = Array.from(e.dataTransfer.items || []);
            // Entries must be taken synchronously, before the first await, or the browser forgets them.
            const entries = items.map(i => (i.webkitGetAsEntry ? i.webkitGetAsEntry() : null));
            const plainFiles = Array.from(e.dataTransfer.files || []);
            if (!entries.some(Boolean)) { this.addFiles(plainFiles.map(f => ({ file: f, path: f.name })), []); return; }

            const out = [], dirs = [];
            for (const en of entries) {
                if (!en) continue;
                if (en.isDirectory) { dirs.push(en.name); await walk(en, en.name + '/', out); }
                else out.push({ file: await fileOf(en), path: en.name });
            }
            this.addFiles(out, dirs);
        },
        pickFiles(e) {
            this.addFiles(Array.from(e.target.files).map(f => ({ file: f, path: f.name })), []);
            e.target.value = '';
        },
        pickFolder(e) {
            const files = Array.from(e.target.files).map(f => ({ file: f, path: f.webkitRelativePath || f.name }));
            const dirs = Array.from(new Set(files.map(f => f.path.split('/')[0]).filter(Boolean)));
            this.addFiles(files, dirs);
            e.target.value = '';
        },

        /** Archives each become their own upload; everything else in one drop becomes one folder upload. */
        addFiles(list, dirs) {
            const loose = [];
            for (const f of list) {
                if (JUNK.test(f.path)) continue;
                if (!f.path.includes('/') && ARCHIVE.test(f.file.name)) this.uploadArchive(f.file);
                else loose.push(f);
            }
            if (loose.length) {
                const name = dirs.length === 1 ? dirs[0] : (dirs.length > 1 ? dirs.length + ' folders' : 'Loose files');
                this.uploadFolder(loose, name);
            }
        },

        track(name, bytes) {
            const u = { key: uid(), name: name, bytes: bytes, sent: 0, pct: 0, meta: 'Waiting…', error: '', done: false, cancelled: false, job: null };
            this.uploads.unshift(u);
            return this.uploads[0];
        },
        progress(u, add) {
            u.sent += add;
            u.pct = u.bytes ? Math.min(100, Math.round(u.sent / u.bytes * 100)) : 100;
            u.meta = human(u.sent) + ' of ' + human(u.bytes);
        },

        async uploadArchive(file) {
            const u = this.track(file.name, file.size);
            if (file.size > cfg.maxBytes) { u.error = 'Larger than ' + cfg.maxLabel + '.'; return; }
            try {
                const total = Math.max(1, Math.ceil(file.size / CHUNK));
                const key = uid();
                for (let i = 0; i < total; i++) {
                    if (u.cancelled) return;
                    const blob = file.slice(i * CHUNK, (i + 1) * CHUNK);
                    await call('POST', '/upload/chunk?upload=' + key + '&index=' + i + '&total=' + total + '&name=' + encodeURIComponent(file.name), blob, true);
                    this.progress(u, blob.size);
                }
                u.meta = 'Unpacking on the panel…';
                const r = await call('POST', '/upload/finish', { upload: key, name: file.name, total: total });
                this.handOff(u, r.job);
            } catch (e) { u.error = e.message; }
        },

        async uploadFolder(files, name) {
            const bytes = files.reduce((n, f) => n + f.file.size, 0);
            const u = this.track(name + ' (' + files.length + ' files)', bytes);
            if (bytes > cfg.maxBytes) { u.error = 'Larger than ' + cfg.maxLabel + '.'; return; }
            try {
                const start = await call('POST', '/upload/folder/start', { name: name, files: files.length, bytes: bytes });
                u.job = start.job;
                const queue = files.slice();
                const worker = async () => {
                    while (queue.length && !u.cancelled && !u.error) {
                        const f = queue.shift();
                        const total = Math.max(1, Math.ceil(f.file.size / CHUNK));
                        for (let i = 0; i < total; i++) {
                            if (u.cancelled) return;
                            const blob = f.file.slice(i * CHUNK, (i + 1) * CHUNK);
                            await call('POST', '/upload/folder/file?job=' + u.job + '&index=' + i + '&total=' + total + '&path=' + encodeURIComponent(f.path), blob, true);
                            this.progress(u, blob.size);
                        }
                    }
                };
                await Promise.all(Array.from({ length: PARALLEL }, worker));
                if (u.cancelled) return;
                u.meta = 'Scanning the folder…';
                await call('POST', '/upload/folder/finish', { job: u.job });
                this.handOff(u, u.job);
            } catch (e) { u.error = e.message; }
        },

        handOff(u, job) {
            u.done = true;
            this.$wire.trackJob(job, u.name);
            this.remove(u);
        },
        async cancel(u) {
            u.cancelled = true;
            this.remove(u);
            if (u.job) { try { await call('DELETE', '/jobs/' + u.job); } catch (e) {} }
        },
        remove(u) { this.uploads = this.uploads.filter(x => x.key !== u.key); },
    };
};
</script>
@endonce

<div wire:ignore
     x-data="acmUploader(@js(['base' => $base, 'csrf' => csrf_token(), 'maxBytes' => $maxBytes, 'maxLabel' => $maxLabel]))"
     x-on:beforeunload.window="if (busy()) { $event.preventDefault(); $event.returnValue = ''; }">
    <style>
        .acm-drop{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.6rem;text-align:center;
            padding:2rem 1rem;border:2px dashed rgba(128,128,128,.35);border-radius:.75rem;transition:border-color .15s,background-color .15s}
        .acm-drop.over{border-color:var(--primary-500);background:color-mix(in oklab,var(--primary-500) 8%,transparent)}
        .acm-drop .acm-drop-icon{width:2.5rem;height:2.5rem;opacity:.5}
        .acm-drop-title{font-weight:600;font-size:1rem;margin:0}
        .acm-drop-hint{font-size:.85rem;opacity:.65;margin:0;max-width:42rem}
        .acm-drop-buttons{display:flex;flex-wrap:wrap;gap:.5rem;justify-content:center;margin-top:.25rem}
        .acm-up{display:grid;gap:.35rem;padding:.65rem .8rem;border:1px solid rgba(128,128,128,.2);border-radius:.6rem;margin-top:.6rem}
        .acm-up-row{display:flex;align-items:center;gap:.6rem;font-size:.875rem}
        .acm-up-name{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0;flex:1}
        .acm-up-meta{opacity:.65;font-size:.8rem;white-space:nowrap}
        .acm-bar{height:.375rem;border-radius:999px;background:rgba(128,128,128,.2);overflow:hidden}
        .acm-bar > i{display:block;height:100%;background:var(--primary-500);transition:width .3s}
        .acm-up-err{color:var(--danger-600);font-size:.8rem}
    </style>

    <x-filament::section icon="tabler-upload" heading="Upload content"
        description="Cars, tracks, skins and weather. Drop archives or whole folders; you can check what was found before anything is installed.">
        @if (! $canWrite)
            <p class="acm-drop-hint">You need file create and update permissions on this server to upload content.</p>
        @else
            <div class="acm-drop" :class="{ over: over }"
                 x-on:dragover.prevent="over = true" x-on:dragleave.prevent="over = false" x-on:drop.prevent="drop($event)">
                <x-filament::icon icon="tabler-cloud-upload" class="acm-drop-icon" />
                <p class="acm-drop-title">Drop archives or folders here</p>
                <p class="acm-drop-hint">
                    .zip, .7z, .rar or .tar.gz archives, a single car or track folder, or a whole <code>content</code> folder with many cars and tracks.
                    Up to {{ $maxLabel }} per upload.
                </p>
                <div class="acm-drop-buttons">
                    <x-filament::button icon="tabler-file-zip" color="primary" x-on:click="$refs.files.click()">Choose archives</x-filament::button>
                    <x-filament::button icon="tabler-folder" color="gray" x-on:click="$refs.folder.click()">Choose a folder</x-filament::button>
                </div>
                <input x-ref="files" type="file" multiple hidden accept=".zip,.7z,.rar,.tar,.gz,.tgz" x-on:change="pickFiles($event)">
                <input x-ref="folder" type="file" multiple hidden webkitdirectory directory x-on:change="pickFolder($event)">
            </div>

            <template x-for="u in uploads" :key="u.key">
                <div class="acm-up">
                    <div class="acm-up-row">
                        <span class="acm-up-name" x-text="u.name"></span>
                        <span class="acm-up-meta" x-text="u.meta"></span>
                        <x-filament::button size="xs" color="gray" x-show="!u.done && !u.error" x-on:click="cancel(u)">Cancel</x-filament::button>
                        <x-filament::icon-button icon="tabler-x" color="gray" size="sm" label="Dismiss" x-show="u.error" x-on:click="remove(u)" />
                    </div>
                    <div class="acm-bar" x-show="!u.error"><i :style="'width:' + u.pct + '%'"></i></div>
                    <div class="acm-up-err" x-show="u.error" x-text="u.error"></div>
                </div>
            </template>
        @endif
    </x-filament::section>
</div>
