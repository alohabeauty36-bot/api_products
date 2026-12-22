'use strict';
// Ba trang điều khiển app khách: Cài đặt app, Máy khách, Gói.

const scopeName = (scope) => (scope === 'all' ? 'Mọi khách' : scope.startsWith('plan:') ? `Gói ${settings.plans[scope.slice(5)]?.name ?? ''}` : 'Riêng tài khoản này');
let settingScope = 'all';

// ------------------------------------------------------------------ cài đặt app
/** Ô nhập theo kiểu của cài đặt. Trả về { el, read, set, inputs }. */
function valueControl(spec) {
    const attrs = (more = {}) => ({ ariaLabel: spec.label, ...more });
    const num = (more) => h('input', attrs({ type: 'number', min: spec.min, max: spec.max, step: spec.step ?? 1, required: !spec.empty, ...more }));
    const clock = (more) => h('input', attrs({ type: 'time', required: true, ...more }));
    const toNumber = (i) => (i.value === '' ? null : Number(i.value));
    const unit = spec.unit && h('span', {}, spec.unit);
    const wrap = (...items) => h('div', { className: 'value' }, items);
    if (spec.type === 'bool' || spec.type === 'select') {
        const yesNo = spec.type === 'bool';
        const s = h('select', attrs(), (yesNo ? [['1', 'Bật'], ['0', 'Tắt']] : spec.options).map(([v, t]) => h('option', { value: v }, t)));
        return { el: wrap(s), inputs: [s], read: () => (yesNo ? s.value === '1' : s.value), set: (v) => { s.value = yesNo ? (v ? '1' : '0') : String(v); } };
    }
    if (spec.type === 'range' || spec.type === 'time_range') {
        const make = spec.type === 'range' ? num : clock;
        const pair = [make({ ariaLabel: `${spec.label}, từ` }), make({ ariaLabel: `${spec.label}, đến` })];
        return { el: wrap('từ', pair[0], 'đến', pair[1], unit), inputs: pair, read: () => pair.map((i) => (spec.type === 'range' ? toNumber(i) : i.value)),
            set: (v) => pair.forEach((i, k) => { i.value = v?.[k] ?? ''; }) };
    }
    const i = spec.type === 'text' ? h('input', attrs({ maxLength: spec.max, required: !spec.empty, placeholder: 'để trống' }))
        : spec.type === 'time' ? clock() : num(spec.empty ? { placeholder: 'để trống' } : {});
    return { el: wrap(i, unit), inputs: [i], read: () => (['int', 'number'].includes(spec.type) ? toNumber(i) : i.value), set: (v) => { i.value = v ?? ''; } };
}

/** Một dòng cài đặt: tên, cách áp dụng, giá trị. */
function settingRow(spec, scope, onmode) {
    const base = scope === 'all';
    const up = spec.inherited;
    const upMode = { free: 'tự chọn', preset: 'đặt sẵn', locked: 'bắt buộc' }[up?.mode ?? 'free'];
    const mode = h('select', { ariaLabel: `Cách áp dụng: ${spec.label}`, onchange: () => { sync(true); onmode(); } }, [
        ['', base ? 'Khách tự chọn' : `Theo chung: ${upMode}`],
        ...(base ? [] : [['free', 'Khách tự chọn']]), ['preset', 'Đặt sẵn, khách đổi được'], ['locked', 'Bắt buộc'],
    ].map(([v, t]) => h('option', { value: v }, t)));
    const control = valueControl(spec);
    const note = h('small');
    const inheritedValue = up && up.mode !== 'free' ? up.value : spec.default;
    const managed = () => mode.value === 'preset' || mode.value === 'locked';
    const sync = (changed) => {
        // Chuyển sang tự đặt thì giữ giá trị đang thấy làm điểm bắt đầu
        if (!managed()) control.set(mode.value === '' ? inheritedValue : spec.default);
        control.inputs.forEach((i) => { i.disabled = !managed(); });
        note.textContent = !managed() && mode.value === '' && up && up.mode !== 'free' ? `Đang theo: ${scopeName(up.scope)}` : '';
        row.dataset.mode = mode.value || up?.mode || 'free';
        if (changed && managed()) control.inputs[0].focus();
    };
    const row = h('div', { className: 'setting' }, h('div', {}, h('strong', {}, spec.label), spec.hint && h('small', {}, spec.hint)), mode, h('div', {}, control.el, note));
    mode.value = spec.own?.mode ?? '';
    sync(false);
    if (managed()) control.set(spec.own.value);
    return { spec, row, control, own: () => mode.value !== '', item: () => (mode.value === '' ? null : [spec.name, { mode: mode.value, value: managed() ? control.read() : null }]) };
}

async function showAppSettings(main, tab) {
    let data;
    try {
        data = await api('GET', `/app-settings?${new URLSearchParams({ scope: settingScope })}`);
    } catch (err) {
        if (settingScope === 'all') throw err;
        settingScope = 'all';           // tài khoản vừa bị xóa
        toast(err.message, true);
        return showAppSettings(main, tab);
    }
    const { scope, account } = data;
    const accounts = data.custom_accounts.map((a) => [`account:${a.id}`, `${a.username} (${a.count} mục riêng)`]);
    if (account && !accounts.some(([v]) => v === scope)) accounts.push([scope, account.username]);
    const option = ([v, t]) => h('option', { value: v }, t);
    const pick = h('select', { onchange: async (e) => {
        const next = e.target.value;
        if (!(await leavePage())) { e.target.value = scope; return; }
        settingScope = next;
        await open('app', view.current);
    } }, option(['all', 'Mọi khách']), Object.entries(settings.plans).map(([k, p]) => option([`plan:${k}`, `Gói ${p.name}`])),
    accounts.length > 0 && h('optgroup', { label: 'Riêng từng tài khoản' }, accounts.map(option)));
    pick.value = scope;

    // Mỗi nhóm một tab, số trên tab là số mục bạn đang đặt ở nhóm đó
    const groups = data.groups.map((g) => {
        const key = slug(g.title);
        const rows = g.items.map((spec) => settingRow(spec, scope, () => view.count(key, count())));
        const count = () => rows.filter((r) => r.own()).length;
        return { key, label: g.title, count: count(), rows, part: h('div', {}, rows.map((r) => r.row)) };
    });
    const rows = groups.flatMap((g) => g.rows);
    const save = form(groups.map((g) => g.part), 'Lưu và gửi tới app', async () => {
        try {
            await api('PUT', '/app-settings', { scope, items: Object.fromEntries(rows.map((r) => r.item()).filter(Boolean)) });
        } catch (err) {
            err.input = rows.find((r) => err.message.startsWith(r.spec.label))?.control.inputs[0];      // mở đúng tab có ô sai
            throw err;
        }
        delete save.dataset.dirty;
        toast('Đã lưu. App khách nhận trong vòng 30 phút, hoặc ngay khi mở lại app');
    });
    const shopee = scope === 'all' && shopeeForm();
    const view = tabs([...groups.map((g) => ({ ...g, panel: save })), shopee && { key: 'form-shopee', label: 'Form Shopee', panel: shopee }], tab, (key) => setTab('app', key));
    main.replaceChildren(pageHead('Cài đặt app', 'Riêng tài khoản đè lên gói, gói đè lên cài đặt cho mọi khách.'),
        h('div', { className: 'scope' }, h('label', {}, h('span', {}, 'Áp dụng cho'), pick, h('small', {}, 'Đặt riêng cho một khách: mở khách đó trong Tài khoản, tab Quản lý')),
            h('dl', {}, h('dt', { className: 'free' }, 'Khách tự chọn'), h('dd', {}, 'Bạn không can thiệp. Ô mờ là giá trị có sẵn trong app.'),
                h('dt', { className: 'preset' }, 'Đặt sẵn'), h('dd', {}, 'App đổi theo khi bạn đổi giá trị, khách vẫn chỉnh lại được.'),
                h('dt', { className: 'locked' }, 'Bắt buộc'), h('dd', {}, 'App luôn dùng giá trị này, khách không đổi được.'))),
        view.bar, h('div', { className: 'card' }, save, ...(shopee ? [shopee] : [])));
}

/** Sửa cách điền form Shopee cho mọi app mà không phải ra bản mới. */
function shopeeForm() {
    const box = form([h('p', {}, 'Shopee đổi tên nút hay vị trí ô làm app không điền được thì sửa ở đây. Mọi app dùng ngay, không phải cài bản mới.'),
        h('p', { className: 'notice' }, 'Viết sai có thể làm app ngừng đăng được. Thử trên máy của bạn trước khi để qua đêm.'),
        field('Phần cần đổi, viết dạng JSON', 'app_form', settings.app_form, { type: 'textarea', maxLength: 20000, spellcheck: false, className: 'code',
            placeholder: '{"next_buttons": ["Tiếp theo", "Tiếp tục"]}',
            hint: 'Cấu trúc giống file data/shopee_form.json trong thư mục app. Chỉ ghi mục cần đổi. Bỏ trống là dùng hoàn toàn cấu hình của app' })],
    'Lưu cấu hình form', async (data) => {
        settings = await api('PUT', '/settings', data);
        delete box.dataset.dirty;
        toast('Đã lưu. App khách nhận trong vòng 30 phút, hoặc ngay khi mở lại app');
    });
    return box;
}

// ------------------------------------------------------------------ máy khách
const deviceFilter = { q: '', status: '' };
const DEVICE_STATES = { synced: ['Đã nhận', 'ok'], waiting: ['Chờ nhận', 'warn'], unsupported: ['App quá cũ', 'bad'], blocked: ['Khóa hoặc hết hạn', ''] };

const showDevices = (main) => listPage(main, {
    title: 'Máy khách', text: `Mọi máy đã đăng nhập app. Từ bản ${settings.config_app_version} app mới nhận được cài đặt từ trang này.`,
    path: '/devices', filter: deviceFilter, search: 'Tìm mã máy, tên máy, tài khoản',
    states: [['', 'Tất cả', 'total'], ['synced', 'Đã nhận cài đặt', 'synced'], ['waiting', 'Chờ nhận', 'waiting'], ['unsupported', 'App quá cũ', 'unsupported'],
        ['old_app', 'Chưa lên bản mới', 'old_app'], ['blocked', 'Khóa hoặc hết hạn', 'blocked']],
    heads: ['Máy', 'Khách', 'Bản app', 'Dùng gần nhất', 'Cài đặt', ''], empty: 'Chưa có máy nào đăng nhập.',
    row: (d, reload) => ({ open: () => accountDialog(d.account.id, reload, 'may'), cells: [
        h('td', {}, h('code', {}, d.code), sub(d.name)), h('td', {}, link(d.account.username, () => accountDialog(d.account.id, reload, 'may')), sub(d.account.full_name)),
        num(d.app_version || 'Không rõ', d.old_app && sub('chưa lên bản mới')), num(time(d.last_seen)),
        h('td', {}, tag(...DEVICE_STATES[d.state]), d.state === 'synced' && sub(time(d.config_at))),
        h('td', { className: 'act' }, button('Xóa máy', async () => {
            if (!(await ask(`Xóa máy ${d.code} của ${d.account.username}?`, 'Máy này phải đăng nhập lại mới dùng tiếp được.', 'Xóa máy', true))) return;
            await api('DELETE', `/accounts/${d.account.id}/devices/${d.id}`);
            toast('Đã xóa máy');
            await reload();
        }, 'danger'))] }),
});

// ------------------------------------------------------------------ gói
async function showPlans(main) {
    settings = await api('GET', '/settings');
    const keys = settings.plans_editable;
    const value = (key, name) => settings.plans[key][name];
    const cell = (key, name, label, opts) => h('td', {}, h('input', { name: `${key}.${name}`, value: value(key, name) ?? '', ariaLabel: `${label}, gói ${settings.plans[key].name}`, ...opts }));
    const line = (label, hint, make) => h('tr', {}, h('th', { scope: 'row' }, label, h('small', {}, hint)), keys.map(make));
    const limit = (label, name, hint, min = 1) => line(label, hint, (k) => cell(k, name, label, { type: 'number', min, placeholder: 'Không giới hạn' }));
    const box = form([h('div', { className: 'plans' }, h('table', {},
        h('thead', {}, h('tr', {}, h('td', {}), keys.map((k) => h('th', { scope: 'col' }, `Gói ${settings.plans[k].name}`)))),
        h('tbody', {}, line('Tên gói', 'Hiện trong app của khách', (k) => cell(k, 'name', 'Tên gói', { required: true, maxLength: 50 })),
            limit('Ảnh mỗi sản phẩm', 'max_images', 'Tính cả ảnh đại diện, ít nhất 9', 9), limit('Video mỗi sản phẩm', 'max_videos', 'Lấy từ kho của bạn'),
            line('Nhiều tên, mô tả', 'Mỗi shop một bộ nội dung', (k) => h('td', {}, checkbox('Được dùng', `${k}.multi_content`, value(k, 'multi_content')))),
            line('Ảnh, video kho VIP', 'Thư mục riêng tư, tải qua máy chủ', (k) => h('td', {}, checkbox('Được nhận', `${k}.vip_media`, value(k, 'vip_media')))),
            limit('Số shop', 'max_shops', 'Điền sẵn khi tạo tài khoản mới'), limit('Số máy', 'max_devices', 'Điền sẵn khi tạo tài khoản mới'),
            h('tr', {}, h('th', { scope: 'row' }, 'Dùng tạm khi mất mạng', h('small', {}, 'Quá số giờ này app dừng tới khi có mạng lại')), h('td', { colSpan: keys.length }, h('div', { className: 'value' },
                h('input', { name: 'offline_hours', type: 'number', min: 1, max: 720, required: true, value: settings.offline_hours, ariaLabel: 'Số giờ dùng tạm khi mất mạng' }), h('span', {}, 'giờ, cho mọi gói')))))))],
    'Lưu các gói', async (data) => {
        const plans = {};
        for (const [name, v] of Object.entries(data)) {
            const [key, part] = name.split('.');
            if (part) (plans[key] ??= {})[part] = part.startsWith('max_') && v !== null ? Number(v) : v;
        }
        settings = await api('PUT', '/plans', { plans, offline_hours: Number(data.offline_hours) });
        delete box.dataset.dirty;
        toast('Đã lưu các gói');
        await open('plans');
    });
    main.replaceChildren(pageHead('Gói', 'Ảnh, video và nhiều tên áp dụng ngay cho mọi khách của gói. Số shop, số máy của khách cũ sửa trong Tài khoản. Để trống là không giới hạn.'), h('div', { className: 'card' }, box));
}
