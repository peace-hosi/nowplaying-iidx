'use strict';

(() => {
    const root = document.querySelector('#control');
    const find = (selector) => root.querySelector(selector);
    const all = (selector) => [...root.querySelectorAll(selector)];
    const waitingList = find('#waiting-list');
    const rosterList = find('#roster-list');
    const addForm = find('#add-player');
    const settingsForm = find('#settings-form');
    const editForm = find('#edit-player');
    const editDialog = find('#edit-dialog');
    const connection = find('#connection');
    const notice = find('#notice');
    const editStatus = find('#edit-status');
    const settingsStatus = find('#settings-status');

    let state;
    let selected = null;
    let drag = null;
    let suppressClick = false;
    let busy = false;
    let expired = false;
    let editing = null;
    let settingsBase = null;
    let waitingKey;
    let rosterKey;

    function message(node, text = '') {
        node.textContent = text;
        node.hidden = !text;
    }

    function status(text, kind) {
        connection.textContent = text;
        connection.dataset.status = kind;
    }

    function player(id) {
        return state?.players.find((entry) => entry.id === id);
    }

    function button(text, attributes) {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = text;
        Object.assign(node.dataset, attributes);
        return node;
    }

    function renderWaiting() {
        const key = JSON.stringify(state.waiting);
        if (key === waitingKey) return;
        waitingKey = key;
        waitingList.replaceChildren(...state.waiting.map(({ id, name }) => {
            const chip = button(name, { player: id });
            chip.className = 'player-chip';
            return chip;
        }));
        find('#waiting-count').textContent = String(state.waiting.length);
        find('#waiting-empty').hidden = state.waiting.length !== 0;
    }

    function renderRoster() {
        const key = JSON.stringify(state.players);
        if (key === rosterKey) return;
        rosterKey = key;
        if (state.players.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'muted';
            empty.textContent = '参加者がまだ登録されていません';
            rosterList.replaceChildren(empty);
            return;
        }
        rosterList.replaceChildren(...state.players.map(({ id, name, active }) => {
            const row = document.createElement('div');
            row.className = 'roster-row';
            const label = document.createElement('span');
            const participation = document.createElement('small');
            participation.textContent = active ? '参加中' : '退出済み';
            label.append(document.createTextNode(name), participation);
            const edit = button('編集', { edit: id });
            edit.setAttribute('aria-label', name + 'を編集');
            row.append(label, edit);
            return row;
        }));
    }

    function fillSettings() {
        for (const field of settingsForm.querySelectorAll('[name]')) {
            field.value = state.settings[field.name] ?? '';
        }
    }

    function updateControls() {
        if (!state) return;
        const locked = busy || expired;
        for (const node of all('[data-mode], [data-action], [data-target], [data-player], [data-edit], #add-player input, #add-player button, #settings-form input, #settings-form select, #settings-form button, #save-edit, #delete-player')) {
            node.disabled = locked;
        }

        for (const node of all('[data-mode]')) {
            node.setAttribute('aria-pressed', String(node.dataset.mode === state.mode));
        }
        find('[data-action="swap"]').disabled = locked || state.mode === 'dp' ||
            (state.slots['1p'] === null && state.slots['2p'] === null);
        find('[data-action="undo"]').disabled = locked || !state.canUndo;
        find('[data-action="clear"]').disabled = locked || Object.values(state.slots).every((id) => id === null);

        const chosen = player(selected);
        const canReturn = Boolean(chosen && Object.values(state.slots).includes(selected));
        find('#return-waiting').hidden = !canReturn;
        find('#return-waiting').disabled = locked || !canReturn;
        find('#selection').textContent = chosen
            ? chosen.name + ' を選択中。配置先をタップしてください。'
            : 'プレイヤーを選び、配置先をタップ。PCではドラッグでも交代できます。';

        for (const side of all('.side')) {
            const target = side.dataset.drop;
            const id = state.slots[target];
            const seat = side.querySelector('button');
            const name = player(id)?.name;
            side.hidden = (target === 'dp') !== (state.mode === 'dp');
            seat.querySelector('.seat-name').textContent = name ?? '空席';
            seat.dataset.occupied = String(id !== null);
            seat.classList.toggle('is-selected', id !== null && id === selected);
            seat.classList.toggle('is-destination', Boolean(chosen) && id !== selected);
            seat.disabled = locked || (id === null && !chosen);
        }

        for (const chip of all('[data-player]')) {
            chip.setAttribute('aria-pressed', String(Number(chip.dataset.player) === selected));
        }
    }

    function accept(next) {
        if (state && next.version <= state.version) return;
        const modeChanged = state && next.mode !== state.mode;
        const selectedMoved = state && selected !== null && Object.keys(next.slots).some(
            (slot) => (state.slots[slot] === selected) !== (next.slots[slot] === selected)
        );
        state = next;
        if (!player(selected)?.active || modeChanged || selectedMoved) selected = null;
        renderWaiting();
        renderRoster();
        if (settingsBase === null) fillSettings();
        updateControls();
    }

    function expire() {
        expired = true;
        status('ログイン期限切れ', 'offline');
        message(notice, '管理画面を再読み込みしてログインしてください。');
        updateControls();
    }

    async function write(action, parameters = {}, feedback = notice) {
        if (!state || busy || expired) return false;
        const version = state.version;
        busy = true;
        message(feedback);
        updateControls();
        try {
            const result = await iidx.request('api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': root.dataset.csrf },
                body: JSON.stringify({ action, version, ...parameters }),
            });
            if (result.state) accept(result.state);
            if (result.status === 401) expire();
            if (!result.ok) {
                message(feedback, result.error ?? '保存できませんでした。');
                return false;
            }
            selected = null;
            status('同期中', 'online');
            return true;
        } catch {
            status('再接続中', 'offline');
            message(feedback, '保存の応答がありません。同期後に操作結果を確認してください。');
            return false;
        } finally {
            busy = false;
            updateControls();
        }
    }

    function select(id) {
        selected = selected === id ? null : id;
        updateControls();
    }

    find('.board').addEventListener('click', (event) => {
        const target = event.target.closest('button');
        if (!state || busy || expired || suppressClick) return;
        if (!target) {
            if (event.target.closest('[data-drop="waiting"]') && !find('#return-waiting').hidden) {
                write('assign', { id: selected, target: 'waiting' });
            }
            return;
        }
        if (target.disabled) return;
        const { mode, action, player: id, target: slot, edit } = target.dataset;
        if (mode) write('mode', { mode });
        if (action) write(action);
        if (id) select(Number(id));
        if (slot) {
            if (selected !== null && selected !== state.slots[slot]) {
                write('assign', { id: selected, target: slot });
            } else if (state.slots[slot] != null) {
                select(state.slots[slot]);
            }
        }
        if (edit) openEditor(Number(edit));
    });

    const board = find('.board');
    board.addEventListener('pointerdown', (event) => {
        if (!state || busy || expired || event.button !== 0 || event.pointerType === 'touch') return;
        const source = event.target.closest('button[data-player], button[data-occupied="true"]');
        if (!source || source.disabled) return;
        drag = {
            pointer: event.pointerId,
            id: Number(source.dataset.player ?? state.slots[source.dataset.target]),
            x: event.clientX,
            y: event.clientY,
            started: false,
            target: null,
        };
        source.setPointerCapture(event.pointerId);
    });

    function dropTarget(event) {
        return document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-drop]') ?? null;
    }

    window.addEventListener('pointermove', (event) => {
        if (!drag || drag.pointer !== event.pointerId) return;
        if (!drag.started && Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 6) return;
        drag.started = true;
        board.classList.add('is-dragging');
        const target = dropTarget(event);
        if (target !== drag.target) {
            drag.target?.classList.remove('drop-active');
            target?.classList.add('drop-active');
            drag.target = target;
        }
    });

    function finishDrag(event) {
        if (!drag || drag.pointer !== event.pointerId) return;
        const { id, started, target } = drag;
        drag = null;
        board.classList.remove('is-dragging');
        target?.classList.remove('drop-active');
        if (!started || event.type === 'pointercancel') return;
        suppressClick = true;
        setTimeout(() => { suppressClick = false; }, 0);
        const destination = dropTarget(event);
        if (destination) write('assign', { id, target: destination.dataset.drop });
    }
    window.addEventListener('pointerup', finishDrag);
    window.addEventListener('pointercancel', finishDrag);

    addForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (await write('add', { name: addForm.elements.name.value })) {
            addForm.reset();
            addForm.elements.name.focus();
        }
    });

    function openEditor(id) {
        editing = player(id);
        if (!editing) return;
        find('#edit-name').value = editing.name;
        find('#edit-active').checked = editing.active;
        message(editStatus);
        editDialog.showModal();
    }

    function editorIsCurrent() {
        const current = player(editing?.id);
        if (!current || current.name !== editing.name || current.active !== editing.active) {
            message(editStatus, '別の端末で変更されました。編集を開き直してください。');
            return false;
        }
        return true;
    }

    find('#cancel-edit').addEventListener('click', () => editDialog.close());
    editForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!editorIsCurrent()) return;
        const name = find('#edit-name').value;
        const active = find('#edit-active').checked;
        if (await write('edit', { id: editing.id, name, active }, editStatus)) editDialog.close();
    });

    find('#delete-player').addEventListener('click', async () => {
        if (!editorIsCurrent()) return;
        const { id, name } = editing;
        if (!window.confirm('「' + name + '」の登録を削除しますか？\n削除が最後の操作であれば、UNDOで取り消せます。')) return;
        if (await write('delete', { id }, editStatus)) {
            editDialog.close();
            find('#roster summary').focus();
        }
    });

    settingsForm.addEventListener('input', () => {
        settingsBase ??= JSON.stringify(state.settings);
    });
    find('#reset-settings').addEventListener('click', () => {
        settingsBase = JSON.stringify(state.settings);
        for (const field of settingsForm.querySelectorAll('[name]')) field.value = '';
        message(settingsStatus, '「表示設定を保存」で既定値を適用します。');
    });
    find('#display-options').addEventListener('toggle', (event) => {
        if (!event.target.open && state && !busy) {
            settingsBase = null;
            fillSettings();
            message(settingsStatus);
        }
    });
    settingsForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (settingsBase !== null && settingsBase !== JSON.stringify(state.settings)) {
            message(settingsStatus, '別の端末で表示設定が更新されました。表示設定を開き直してください。');
            return;
        }
        const settings = Object.fromEntries(new FormData(settingsForm));
        if (await write('settings', { settings }, settingsStatus)) {
            settingsBase = null;
            fillSettings();
            message(settingsStatus, '表示設定を保存しました。');
        }
    });

    function overlayUrl(mode) {
        const url = new URL('overlay.php', location.href);
        url.searchParams.set('mode', mode);
        return url.href;
    }

    find('#preview-mode').addEventListener('change', (event) => {
        find('#preview').src = overlayUrl(event.target.value);
    });

    find('.obs-links').addEventListener('click', async (event) => {
        const target = event.target.closest('[data-copy]');
        if (!target) return;
        const url = overlayUrl(target.dataset.copy);
        const fallback = find('#copy-fallback');
        try {
            await navigator.clipboard.writeText(url);
            fallback.hidden = true;
            message(find('#copy-status'), 'URLをコピーしました。');
        } catch {
            fallback.value = url;
            fallback.hidden = false;
            fallback.select();
            message(find('#copy-status'), 'URLが選択されています。端末のコピー操作でコピーしてください。');
        }
    });

    iidx.poll('api.php?view=control', 1000, (next) => {
        if (expired) return;
        accept(next);
        status('同期中', 'online');
    }, (code) => {
        if (code === 401) {
            expire();
            return false;
        }
        status('再接続中', 'offline');
    });
})();
