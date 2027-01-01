/**
 * File Review (admin/files-review).
 *
 * Plain JavaScript, no build step. Everything is delegated from the document, so it keeps
 * working when the CMS swaps the GridField or the page content in (pjax / ajax paging).
 *
 * The server sends ready-made, escaped HTML for the expanded rows and dialogs. Anything built
 * here uses textContent / DOM methods, never innerHTML with data.
 */
(function () {
    'use strict';

    if (window.assetsOverviewAdminLoaded) {
        return;
    }
    window.assetsOverviewAdminLoaded = true;

    /** @type {HTMLDialogElement|null} */
    let dialog = null;
    /** True when the list needs reloading after the dialog closes (a move or merge changed rows). */
    let reloadOnClose = false;
    /** True while "Update file details" is running. */
    let updating = false;

    /**
     * @returns {HTMLElement|null} the element with the endpoint address and security token
     */
    function root() {
        return document.querySelector('.ao');
    }

    /**
     * @param {string} action e.g. "detail"
     * @param {Object<string, string|number>} [params] query string values
     * @returns {string}
     */
    function actionUrl(action, params) {
        const base = root() ? root().dataset.aoUrl : '/admin/files-review';
        const query = new URLSearchParams(params || {}).toString();
        return base + '/' + action + (query ? '?' + query : '');
    }

    /**
     * @returns {FormData} a form body that carries the security token
     */
    function tokenData() {
        const data = new FormData();
        data.append('SecurityID', root() ? root().dataset.aoToken : '');
        return data;
    }

    /**
     * @param {string} url
     * @returns {Promise<string>} the response text
     */
    async function getText(url) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok) {
            throw new Error('Request failed (' + response.status + ')');
        }
        return response.text();
    }

    /**
     * @param {string} action
     * @param {FormData} data
     * @returns {Promise<Object>} parsed JSON (also for error statuses)
     */
    async function postJson(action, data) {
        const response = await fetch(actionUrl(action), {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        try {
            return await response.json();
        } catch (e) {
            return { ok: false, message: 'Unexpected response (' + response.status + ')' };
        }
    }

    /**
     * @returns {HTMLDialogElement}
     */
    function getDialog() {
        if (dialog && document.body.contains(dialog)) {
            return dialog;
        }
        dialog = document.createElement('dialog');
        dialog.className = 'ao-dialog';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'ao-dialog__close btn btn-outline-secondary btn-sm';
        close.textContent = 'Close';
        close.setAttribute('data-ao-close', '');
        const content = document.createElement('div');
        content.className = 'ao-dialog__content';
        dialog.append(close, content);
        dialog.addEventListener('close', () => {
            // stop a video or sound that is still playing
            content.textContent = '';
            if (reloadOnClose) {
                reloadOnClose = false;
                reloadList();
            }
        });
        document.body.appendChild(dialog);
        return dialog;
    }

    /**
     * Reload just the list, so the filters, sorting and page number are kept.
     *
     * @param {function} [done] called when the new list is in place
     */
    function reloadList(done) {
        const grid = document.querySelector('.ao-grid');
        if (grid && window.jQuery && window.jQuery.fn.entwine) {
            window.jQuery(grid).entwine('ss').reload({}, done);
        } else {
            window.location.reload();
        }
    }

    /**
     * @param {Node|string} content a node, or trusted server HTML
     */
    function openDialog(content) {
        const element = getDialog();
        const holder = element.querySelector('.ao-dialog__content');
        holder.textContent = '';
        if (typeof content === 'string') {
            holder.innerHTML = content;
        } else {
            holder.appendChild(content);
        }
        if (!element.open) {
            element.showModal();
        }
    }

    /**
     * @param {string} url
     * @param {string} kind image | pdf | video | audio | text
     * @param {string} name
     */
    function openPreview(url, kind, name) {
        const wrap = document.createElement('div');
        wrap.className = 'ao-preview';
        const title = document.createElement('h3');
        title.textContent = name;
        wrap.appendChild(title);
        const note = document.createElement('p');
        note.textContent = 'This file can not be shown. Use download instead.';
        const element = document.createElement(
            { image: 'img', pdf: 'iframe', text: 'iframe', video: 'video', audio: 'audio' }[kind] || 'p'
        );
        if (element.tagName === 'P') {
            wrap.appendChild(note);
        } else {
            element.addEventListener('error', () => element.replaceWith(note));
            element.src = url;
            if (kind === 'image') {
                element.alt = name;
            } else {
                element.title = name;
                element.controls = true;
            }
            wrap.appendChild(element);
        }
        openDialog(wrap);
    }

    /**
     * Copy with a hidden text box, which works on http as well as https.
     *
     * @param {string} text
     * @returns {boolean} false when the browser would not copy it
     */
    function copyText(text) {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        const copied = document.execCommand('copy');
        area.remove();
        return copied;
    }

    /**
     * @param {HTMLElement} row a GridField row (tr)
     * @returns {HTMLElement|null} the expanded row under it, if there is one
     */
    function expandedRowOf(row) {
        const next = row.nextElementSibling;
        return next && next.classList.contains('ao-expanded') ? next : null;
    }

    /**
     * Expand or collapse a GridField row. The details are fetched the first time only.
     *
     * @param {HTMLElement} row a tr.ss-gridfield-item
     */
    async function toggleRow(row) {
        const button = row.querySelector('.ao-expand');
        if (!button) {
            return;
        }
        const existing = expandedRowOf(row);
        const open = button.getAttribute('aria-expanded') === 'true';
        button.setAttribute('aria-expanded', open ? 'false' : 'true');
        row.classList.toggle('ao-row--open', !open);
        if (existing) {
            existing.hidden = open;
            return;
        }

        const expanded = document.createElement('tr');
        expanded.className = 'ao-expanded';
        const cell = document.createElement('td');
        cell.colSpan = row.children.length;
        cell.textContent = 'Loading...';
        expanded.appendChild(cell);
        row.after(expanded);
        const fileId = button.dataset.aoFile;
        const url = fileId && fileId !== '0'
            ? actionUrl('detail', { ID: fileId })
            : actionUrl('diskdetail', { ID: button.dataset.aoDetail });
        try {
            cell.innerHTML = await getText(url);
        } catch (e) {
            cell.textContent = 'Could not load the details. ' + e.message;
        }
    }

    /**
     * @param {Element} element anything inside an expanded row or dialog
     * @returns {string|undefined} the file ID
     */
    function fileId(element) {
        const holder = element.closest('[data-ao-id]');
        return holder ? holder.dataset.aoId : undefined;
    }

    /**
     * Remove the row(s) of a file from the list.
     *
     * @param {string|number} id file ID
     */
    function removeRowOfFile(id) {
        const button = document.querySelector('.ao-grid .ao-expand[data-ao-file="' + id + '"]');
        const row = button ? button.closest('tr') : null;
        if (row) {
            const expanded = expandedRowOf(row);
            if (expanded) {
                expanded.remove();
            }
            row.remove();
        }
    }

    /**
     * @param {string} action confirmdelete | mergeform
     * @param {string} id
     */
    async function openDialogFor(action, id) {
        try {
            openDialog(await getText(actionUrl(action, { ID: id })));
        } catch (e) {
            openDialog(document.createTextNode('Could not open this. ' + e.message));
        }
    }

    /**
     * Works out which file is kept and which is deleted, then shows the dry run.
     *
     * @param {HTMLElement} merge the merge form container
     */
    async function showMergePlan(merge) {
        const result = merge.querySelector('[data-ao-plan-result]');
        const picked = merge.querySelector('input[name="Other"]:checked');
        const typed = merge.querySelector('input[name="OtherID"]').value.trim();
        const other = typed || (picked ? picked.value : '');
        if (!/^\d+$/.test(other)) {
            result.textContent = 'Please pick a file, or type a file ID.';
            return;
        }
        const thisId = merge.dataset.aoId;
        const keepOther = merge.querySelector('input[name="Direction"]:checked').value === 'keep-other';
        const params = keepOther ? { RemoveID: thisId, KeepID: other } : { RemoveID: other, KeepID: thisId };
        result.textContent = 'Checking everything that uses these files...';
        try {
            result.innerHTML = await getText(actionUrl('mergeplan', params));
        } catch (e) {
            result.textContent = 'Could not work out the changes. ' + e.message;
        }
    }

    /**
     * Show the folders that match what was typed in the "move" dialog as radio buttons.
     *
     * @param {HTMLInputElement} input the search box
     */
    async function searchFolders(input) {
        const form = input.closest('form');
        const results = form.querySelector('[data-ao-folder-results]');
        const term = input.value.trim();
        results.textContent = '';
        if (term === '') {
            return;
        }
        let data;
        try {
            const response = await fetch(form.dataset.aoFolders + '?' + new URLSearchParams({ q: term }), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            data = await response.json();
        } catch (e) {
            results.textContent = 'Could not look for folders.';
            return;
        }
        if (input.value.trim() !== term) {
            return; // the person has typed more since
        }
        if (!data.folders || data.folders.length === 0) {
            results.textContent = 'No folders found.';
            return;
        }
        data.folders.forEach((folder) => {
            const label = document.createElement('label');
            label.className = 'ao-candidate';
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'FolderID';
            radio.value = String(folder.id);
            radio.required = true;
            label.append(radio, ' ' + folder.path);
            results.appendChild(label);
        });
    }

    /**
     * Delete / merge forms post here.
     *
     * @param {HTMLFormElement} form
     */
    async function submitForm(form) {
        const message = form.querySelector('[data-ao-message]');
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        message.textContent = 'Working...';
        const result = await postJson(form.dataset.aoPost, new FormData(form));
        message.textContent = result.message || '';
        if (!result.ok) {
            button.disabled = false;
            return;
        }
        if (form.dataset.aoPost === 'alignrestore') {
            // show what step 2 would do now
            reloadOnClose = true;
            await showAlignPlan(undefined, form.dataset.aoOnly);
            return;
        }
        if (['mergefiles', 'movefile', 'alignlinks', 'alignrecords', 'quarantinerestore', 'quarantinedelete'].includes(form.dataset.aoPost)) {
            reloadOnClose = true;
        } else if (result.id) {
            removeRowOfFile(result.id);
        }
        form.querySelectorAll('input, button').forEach((element) => {
            element.disabled = true;
        });
    }

    /**
     * Show the dry run: what would be moved and what stays.
     */
    async function showQuarantinePlan(only) {
        openDialog(document.createTextNode('Looking through the files. This can take a while...'));
        const data = tokenData();
        data.append('Only', only || '');
        try {
            const response = await fetch(actionUrl('quarantineplan'), {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) {
                throw new Error('Request failed (' + response.status + ')');
            }
            openDialog(await response.text());
        } catch (e) {
            openDialog(document.createTextNode('Could not work out what to move. ' + e.message));
        }
    }

    /**
     * Move the files, a few per request.
     *
     * @param {HTMLFormElement} form the confirmed dry run
     */
    async function moveFiles(form) {
        const message = form.querySelector('[data-ao-message]');
        const failed = form.querySelector('[data-ao-failed]');
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        message.textContent = 'Starting...';
        let result = await postJson('quarantinestart', new FormData(form));
        const batch = result.batch;
        let moved = 0;
        while (result.ok && batch) {
            const data = tokenData();
            data.append('Batch', batch);
            result = await postJson('quarantinemove', data);
            if (!result.ok) {
                break;
            }
            reloadOnClose = true;
            moved += result.moved;
            result.failed.forEach((text) => {
                const item = document.createElement('li');
                item.textContent = 'Not moved: ' + text;
                failed.appendChild(item);
            });
            message.textContent = moved + ' moved, ' + result.remaining + ' to go...';
            if (!result.remaining) {
                message.textContent = 'Done. ' + moved + ' file(s) moved. See "Review moved files".';
                return;
            }
        }
        message.textContent = (result.message || 'Stopped.') + ' Close this and start again to move the rest.';
    }

    /**
     * "FIX" for a list that is fixed file by file: what would change.
     *
     * @param {string} issue
     */
    async function showFixPlan(issue) {
        openDialog(document.createTextNode('Looking through the files. This can take a while...'));
        const data = tokenData();
        data.append('Issue', issue);
        try {
            const response = await fetch(actionUrl('fixplan'), {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) {
                throw new Error('Request failed (' + response.status + ')');
            }
            openDialog(await response.text());
        } catch (e) {
            openDialog(document.createTextNode('Could not work out what to fix. ' + e.message));
        }
    }

    /**
     * Do the confirmed files, a few per request. Closing the dialog stops it.
     *
     * @param {HTMLFormElement} form with the file IDs and how many to do per request
     */
    async function runInRounds(form) {
        const message = form.querySelector('[data-ao-message]');
        const failed = form.querySelector('[data-ao-failed]');
        const ids = form.elements.IDs.value.split(',');
        const size = Number(form.dataset.aoPerRequest) || 1;
        form.querySelector('button[type="submit"]').disabled = true;
        message.textContent = 'Working... 0 of ' + ids.length;
        let done = 0;
        for (let start = 0; start < ids.length && form.isConnected; start += size) {
            const data = new FormData(form);
            data.set('IDs', ids.slice(start, start + size).join(','));
            let result;
            try {
                result = await postJson(form.dataset.aoRounds, data);
            } catch (e) {
                result = { ok: false, message: e.message };
            }
            if (!result.ok) {
                message.textContent = (result.message || 'Stopped.') + ' Close this and click FIX again to do the rest.';
                return;
            }
            reloadOnClose = true;
            done += result.done;
            result.failed.forEach((text) => {
                const item = document.createElement('li');
                item.textContent = 'Not done: ' + text;
                failed.appendChild(item);
            });
            message.textContent = 'Working... ' + Math.min(start + size, ids.length) + ' of ' + ids.length;
        }
        message.textContent = 'Finished. ' + done + ' file(s) ' + form.dataset.aoDone + '.';
        // closed half way: the list was reloaded before the last round was back
        if (!form.isConnected && done) {
            reloadList();
        }
    }

    /**
     * @param {string} action quarantinelist | quarantinebatch
     * @param {Object<string, string>} [params]
     */
    async function showMovedFiles(action, params) {
        try {
            openDialog(await getText(actionUrl(action, params)));
        } catch (e) {
            openDialog(document.createTextNode('Could not open this. ' + e.message));
        }
    }

    /**
     * The dry run of "Align files", or of the ID links to one file.
     *
     * @param {string} [id] file ID
     * @param {string} [only] from "FIX" on a list: links | add | missing
     */
    async function showAlignPlan(id, only) {
        openDialog(document.createTextNode('Looking through the text and files. This can take a minute...'));
        const data = tokenData();
        data.append('ID', id || '0');
        data.append('Only', only || '');
        try {
            const response = await fetch(actionUrl('alignplan'), {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) {
                throw new Error('Request failed (' + response.status + ')');
            }
            openDialog(await response.text());
        } catch (e) {
            openDialog(document.createTextNode('Could not work out what to change. ' + e.message));
        }
    }

    /**
     * @param {string} text shown next to the "Update file details" button
     */
    function showProgress(text) {
        const progress = document.querySelector('[data-ao-progress]');
        if (progress) {
            progress.textContent = text;
        }
    }

    /**
     * @param {number} seconds
     * @returns {string} e.g. "about 5 minutes"
     */
    function roughDuration(seconds) {
        if (seconds < 60) {
            return 'less than a minute';
        }
        const minutes = Math.round(seconds / 60);
        return 'about ' + minutes + (minutes === 1 ? ' minute' : ' minutes');
    }

    /**
     * Do all the work behind the list, step by step and a few files per request, until done.
     *
     * @param {HTMLElement} button the [data-ao-update] button
     */
    async function updateDetails(button) {
        if (updating) {
            return;
        }
        updating = true;
        button.disabled = true;
        const recheck = button.dataset.aoRecheck ? '1' : '';
        const steps = [
            ['syncbatch', 'checking files in the database'],
            ['scandisk', 'looking for files that are only on disk'],
            ['scanbatch', 'reading files'],
            ['usagebatch', 'finding where files are used'],
            ['finishupdate', 'comparing files'],
        ];
        try {
            for (let step = 0; step < steps.length; step++) {
                const [action, text] = steps[step];
                const label = 'Step ' + (step + 1) + ' of ' + steps.length + ', ' + text;
                showProgress(label + '...');
                let after = 0;
                let result;
                // the speed is measured from the end of the first round of the step
                let first = null;
                do {
                    const data = tokenData();
                    // each round carries on after the last file of the one before
                    data.append('after', String(after));
                    data.append('refresh', action === 'usagebatch' ? recheck : '');
                    result = await postJson(action, data);
                    if (!result.ok) {
                        throw new Error(result.message || 'Stopped.');
                    }
                    after = result.last || 0;
                    if (result.remaining) {
                        first = first || { remaining: result.remaining, time: Date.now() };
                        const done = first.remaining - result.remaining;
                        const left = done > 0
                            ? ', ' + roughDuration(((Date.now() - first.time) / 1000 / done) * result.remaining) + ' left for this step'
                            : '';
                        showProgress(label + ' (' + result.remaining + ' to go' + left + ') ...');
                    }
                } while (result.remaining);
            }
            reloadList(() => showProgress('Done. All file details are up to date.'));
        } catch (e) {
            showProgress(e.message + ' Click the button again to carry on.');
            button.disabled = false;
        }
        updating = false;
    }

    document.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const preview = target.closest('[data-ao-preview]');
        if (preview) {
            openPreview(preview.dataset.aoPreview, preview.dataset.aoKind, preview.dataset.aoName);
            return;
        }

        if (target.closest('[data-ao-close]')) {
            getDialog().close();
            return;
        }

        const dialogButton = target.closest('[data-ao-dialog]');
        if (dialogButton) {
            await openDialogFor(dialogButton.dataset.aoDialog, fileId(dialogButton));
            return;
        }

        const align = target.closest('[data-ao-align]');
        if (align) {
            await showAlignPlan(fileId(align), align.dataset.aoOnly);
            return;
        }

        const planButton = target.closest('[data-ao-plan]');
        if (planButton) {
            await showMergePlan(planButton.closest('[data-ao-merge]'));
            return;
        }

        const copy = target.closest('[data-ao-copy]');
        if (copy) {
            const url = new URL(copy.dataset.aoCopy, document.baseURI).href;
            if (!copyText(url)) {
                window.prompt('Copy this link', url);
                return;
            }
            const label = copy.dataset.aoLabel || copy.textContent;
            copy.dataset.aoLabel = label;
            copy.textContent = 'Copied';
            window.setTimeout(() => {
                copy.textContent = label;
            }, 2500);
            return;
        }

        const clear = target.closest('[data-ao-clear]');
        if (clear) {
            if (updating || !window.confirm('Clear all saved file details? The list will be empty until you run "Update file details" again, which can take a long time with many files.')) {
                return;
            }
            clear.disabled = true;
            const result = await postJson('cleardetails', tokenData());
            if (result.ok) {
                reloadList();
            } else {
                clear.disabled = false;
                window.alert(result.message);
            }
            return;
        }

        const refresh = target.closest('[data-ao-refresh]');
        if (refresh) {
            const cell = refresh.closest('.ao-expanded td');
            const data = tokenData();
            data.append('ID', fileId(refresh));
            refresh.disabled = true;
            refresh.textContent = 'Refreshing...';
            const response = await fetch(actionUrl('refresh'), { method: 'POST', body: data, credentials: 'same-origin' });
            if (response.ok && cell) {
                cell.innerHTML = await response.text();
            } else {
                refresh.textContent = 'Refresh failed';
            }
            return;
        }

        const addToDb = target.closest('[data-ao-addtodb], [data-ao-restore]');
        if (addToDb) {
            const restore = addToDb.hasAttribute('data-ao-restore');
            if (!window.confirm(restore ? 'Restore the record and publish it?' : 'Add this file to the database?')) {
                return;
            }
            const data = tokenData();
            data.append('ID', addToDb.dataset.aoDetailId);
            const message = addToDb.parentElement.querySelector('[data-ao-message]');
            addToDb.disabled = true;
            const result = await postJson(restore ? 'restorerecord' : 'addtodatabase', data);
            message.textContent = result.message || '';
            addToDb.disabled = Boolean(result.ok);
            if (result.ok && result.fileID) {
                // it is a normal file now: show its full details, and let the row open them the normal way
                const cell = addToDb.closest('.ao-expanded td');
                const button = cell ? cell.parentElement.previousElementSibling.querySelector('.ao-expand') : null;
                if (button) {
                    button.dataset.aoFile = String(result.fileID);
                }
                if (cell) {
                    try {
                        cell.innerHTML = await getText(actionUrl('detail', { ID: result.fileID }));
                    } catch (e) {
                        message.textContent = 'Added, but the details could not be loaded. Reload the page.';
                    }
                }
            }
            return;
        }

        const fix = target.closest('[data-ao-fix]');
        if (fix) {
            await showFixPlan(fix.dataset.aoFix);
            return;
        }

        const quarantine = target.closest('[data-ao-quarantine-plan]');
        if (quarantine) {
            await showQuarantinePlan(quarantine.dataset.aoOnly);
            return;
        }

        if (target.closest('[data-ao-quarantine-list]')) {
            await showMovedFiles('quarantinelist');
            return;
        }

        const batch = target.closest('[data-ao-batch]');
        if (batch) {
            await showMovedFiles('quarantinebatch', { Batch: batch.dataset.aoBatch });
            return;
        }

        const update = target.closest('[data-ao-update]');
        if (update) {
            await updateDetails(update);
            return;
        }

        // a click anywhere on a row of the list expands it (but not links, buttons and inputs)
        const row = target.closest('.ao-grid tr.ss-gridfield-item');
        if (row && (target.closest('.ao-expand') || !target.closest('a, button, select, input, textarea'))) {
            await toggleRow(row);
        }
    });

    // a thumbnail that could not be made becomes a plain icon (error events do not bubble: capture)
    document.addEventListener('error', (event) => {
        const target = event.target;
        if (target instanceof HTMLImageElement && target.classList.contains('ao-thumb')) {
            const icon = document.createElement('span');
            icon.className = 'ao-nothumb font-icon-p-attachment';
            icon.setAttribute('aria-hidden', 'true');
            target.replaceWith(icon);
        }
    }, true);

    let folderTimer = null;
    document.addEventListener('input', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target && target.matches('[data-ao-folder-search]')) {
            window.clearTimeout(folderTimer);
            folderTimer = window.setTimeout(() => searchFolders(target), 250);
        }
    });

    /**
     * A list in a row of the main list: saves when a value is picked. The source list is built in;
     * projects can add their own with data-ao-inline-action (the endpoint) and data-ao-inline-field
     * (the name of the posted value). A "note" in the response is shown in [data-ao-inline-note], and
     * "cells" (column name => HTML from the server) replace those cells of the row.
     *
     * @param {HTMLSelectElement} select
     */
    async function saveInline(select) {
        const message = select.parentElement.querySelector('[data-ao-inline-message]');
        const note = select.parentElement.querySelector('[data-ao-inline-note]');
        const data = tokenData();
        data.append('ID', select.dataset.aoFile);
        data.append(select.dataset.aoInlineField || 'SourceID', select.value);
        select.disabled = true;
        message.textContent = 'Saving...';
        const result = await postJson(select.dataset.aoInlineAction || 'setsource', data);
        select.disabled = false;
        message.textContent = result.ok ? 'Saved' : (result.message || 'Not saved');
        if (result.ok) {
            const row = select.closest('tr');
            Object.entries(result.cells || {}).forEach(([column, html]) => {
                const cell = row && row.querySelector('.col-' + column);
                if (cell) {
                    cell.innerHTML = html;
                }
            });
            if (note && typeof result.note === 'string') {
                note.textContent = result.note;
            }
            window.setTimeout(() => {
                message.textContent = '';
            }, 2500);
        }
    }

    document.addEventListener('change', async (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target && target.matches('[data-ao-source-inline], [data-ao-inline-action]')) {
            await saveInline(target);
        }
    });

    document.addEventListener('submit', async (event) => {
        const move = event.target instanceof Element ? event.target.closest('form[data-ao-quarantine]') : null;
        if (move) {
            event.preventDefault();
            await moveFiles(move);
            return;
        }
        const rounds = event.target instanceof Element ? event.target.closest('form[data-ao-rounds]') : null;
        if (rounds) {
            event.preventDefault();
            await runInRounds(rounds);
            return;
        }
        const form = event.target instanceof Element ? event.target.closest('form[data-ao-post]') : null;
        if (form) {
            event.preventDefault();
            await submitForm(form);
        }
    });

    /**
     * File Review was opened for one file (address ends in ?FileID=123, e.g. from the "Open in File
     * Review" link of a same-name or look-alike file): show its details straight away.
     */
    function openFileFromAddress() {
        const id = new URLSearchParams(window.location.search).get('FileID');
        const button = id && /^\d+$/.test(id) ? document.querySelector('.ao-grid .ao-expand[data-ao-file="' + id + '"]') : null;
        const row = button ? button.closest('tr.ss-gridfield-item') : null;
        if (row && button.getAttribute('aria-expanded') !== 'true') {
            toggleRow(row);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', openFileFromAddress);
    } else {
        openFileFromAddress();
    }
})();
