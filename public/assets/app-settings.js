'use strict';
// Ba trang điều khiển app khách: Máy khách, Cài đặt app, Gói. Dùng các hàm chung trong admin.js.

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
function settingRow(spec, scope) {
    const base = scope === 'all';
    const up = spec.inherited;
    const upMode = { free: 'tự chọn', preset: 'đặt sẵn', locked: 'bắt buộc' }[up?.mode ?? 'free'];
    const mode = h('select', { ariaLabel: `Cách áp dụng: ${spec.label}`, onchange: () => sync(true) }, [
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
        note.textContent = managed() ? '' : mode.value === '' && up && up.mode !== 'free' ? `Đang theo: ${scopeName(up.scope)}` : '';
        row.classList.toggle('locked', (mode.value || up?.mode) === 'locked');
        if (changed && managed()) control.inputs[0].focus();
    };
    const row = h('div', { className: 'setting' }, h('div', {}, h('strong', {}, spec.label), spec.hint && h('small', {}, spec.hint)), mode, h('div', {}, control.el, note));
    mode.value = spec.own?.mode ?? '';
    sync(false);
    if (managed()) control.set(spec.own.value);
    return { row, item: () => (mode.value === '' ? null : [spec.name, { mode: mode.value, value: managed() ? control.read() : null }]) };
}

async function showAppSettings(main) {
    let data;
    try {
        data = await api('GET', `/app-settings?${new URLSearchParams({ scope: settingScope })}`);
    } catch (err) {
        if (settingScope === 'all') throw err;
        settingScope = 'all';           // tài khoản vừa bị xóa
        toast(err.message);
        return showAppSettings(main);
    }
    const { scope, account } = data;
    const accounts = data.custom_accounts.map((a) => [`account:${a.id}`, `${a.username} (${a.count} mục riêng)`]);
    if (account && !accounts.some(([v]) => v === scope)) accounts.push([scope, account.username]);
    const option = ([v, t]) => h('option', { value: v }, t);
    const pick = h('select', { onchange: (e) => {
        if (!leavePage()) { e.target.value = scope; return; }
        settingScope = e.target.value;
        open('app');
    } }, option(['all', 'Mọi khách']), Object.entries(settings.plans).map(([k, p]) => option([`plan:${k}`, `Gói ${p.name}`])),
    accounts.length > 0 && h('optgroup', { label: 'Riêng từng tài khoản' }, accounts.map(option)));
    pick.value = scope;

    const rows = [];
    const groups = data.groups.map((g) => h('section', { className: 'card settings' }, h('h2', {}, g.title), g.items.map((spec) => {
        const r = settingRow(spec, scope);
        rows.push(r);
        return r.row;
    })));
    const save = track(form(groups, 'Lưu và gửi tới app', async () => {
        await api('PUT', '/app-settings', { scope, items: Object.fromEntries(rows.map((r) => r.item()).filter(Boolean)) });
        delete save.dataset.dirty;
        toast('Đã lưu. App khách nhận trong vòng 30 phút, hoặc ngay khi mở lại app');
    }));
    save.classList.add('sticky-save');

    main.replaceChildren(h('h1', {}, 'Cài đặt app'),
        h('p', { className: 'muted' }, 'Chỉnh cài đặt bên trong app của khách. Cài đặt riêng của tài khoản đè lên cài đặt của gói, cài đặt của gói đè lên cài đặt cho mọi khách.'),
        h('div', { className: 'bar scope' }, h('label', {}, 'Áp dụng cho', pick),
            h('dl', { className: 'legend' }, h('dt', {}, 'Khách tự chọn'), h('dd', {}, 'bạn không can thiệp; phần mờ là giá trị có sẵn trong app'),
                h('dt', {}, 'Đặt sẵn'), h('dd', {}, 'app đổi theo mỗi khi bạn đổi giá trị, khách vẫn chỉnh lại được'),
                h('dt', {}, 'Bắt buộc'), h('dd', {}, 'app luôn dùng giá trị này, ô trong app bị khóa'))),
        h('p', { className: 'muted' }, 'Muốn đặt riêng cho một khách: vào Tài khoản, bấm tên khách, chọn Cài đặt app riêng.'),
        save, ...(scope === 'all' ? [shopeeForm()] : []));
}

/** Sửa cách điền form Shopee cho mọi app mà không phải ra bản mới. */
function shopeeForm() {
    const box = track(form([field('Phần cần đổi, viết dạng JSON', 'app_form', settings.app_form, { type: 'textarea', maxLength: 20000, spellcheck: false, className: 'code',
        placeholder: '{"next_buttons": ["Tiếp theo", "Tiếp tục"]}',
        hint: 'Cấu trúc giống file data/shopee_form.json trong thư mục app. Chỉ ghi mục cần đổi, mục khác giữ theo app. Bỏ trống là dùng hoàn toàn cấu hình của app' })],
    'Lưu cấu hình form', async (data) => {
        settings = await api('PUT', '/settings', data);
        delete box.dataset.dirty;
        toast('Đã lưu. App khách nhận trong vòng 30 phút, hoặc ngay khi mở lại app');
    }));
    return h('details', { className: 'card', open: settings.app_form !== '' }, h('summary', {}, 'Nâng cao: khi Shopee đổi giao diện'),
        h('p', { className: 'muted' }, 'Shopee đổi tên nút hay vị trí ô làm app không điền được thì sửa ở đây, mọi app dùng ngay mà không phải cài bản mới. Viết sai có thể làm app ngừng đăng được, nên thử trên máy của bạn trước.'), box);
}

// ------------------------------------------------------------------ máy khách
const deviceFilter = { q: '', status: '' };
const DEVICE_STATES = { synced: ['Đã nhận', 'ok'], waiting: ['Chờ nhận', 'warn'], unsupported: ['App quá cũ', 'bad'], blocked: ['Tài khoản bị khóa hoặc hết hạn', ''] };

async function showDevices(main, page = 1) {
    const data = await api('GET', `/devices?${new URLSearchParams({ ...deviceFilter, page })}`);
    const reload = () => showDevices(main, page);
    const c = data.counts;
    const chips = [['', 'Tất cả', c.total], ['synced', 'Đã nhận cài đặt', c.synced], ['waiting', 'Chờ nhận', c.waiting],
        ['unsupported', 'App quá cũ', c.unsupported], ['old_app', 'Chưa lên bản mới', c.old_app], ['blocked', 'Khóa hoặc hết hạn', c.blocked]];
    main.replaceChildren(h('h1', {}, 'Máy khách'),
        h('p', { className: 'muted' }, `Mọi máy đang đăng nhập app. App từ bản ${data.config_app_version} mới nhận được cài đặt từ trang này.`),
        h('div', { className: 'bar', role: 'group', ariaLabel: 'Lọc theo trạng thái' }, chips.map(([key, text, n]) => h('button', { type: 'button', className: 'chip', ariaPressed: String(deviceFilter.status === key),
            onclick: () => { deviceFilter.status = key; open('devices'); } }, text, h('b', {}, n)))),
        h('form', { className: 'bar', onsubmit: (e) => { e.preventDefault(); deviceFilter.q = e.target.q.value; open('devices'); } },
            h('input', { name: 'q', type: 'search', value: deviceFilter.q, placeholder: 'Tìm mã máy, tên máy, tài khoản', ariaLabel: 'Tìm máy' }), h('button', {}, 'Tìm')),
        table(['Máy', 'Tài khoản', 'Bản app', 'Dùng gần nhất', 'Cài đặt', ''], data.items.map((d) => [
            h('td', {}, h('code', {}, d.code), h('div', { className: 'muted' }, d.name)),
            h('td', {}, h('button', { type: 'button', className: 'link', onclick: () => accountDialog(d.account.id, reload).catch((err) => toast(err.message)) }, d.account.username), h('div', { className: 'muted' }, d.account.full_name)),
            h('td', { className: 'num' }, d.app_version || 'không rõ', d.old_app && h('div', { className: 'muted' }, 'chưa lên bản mới')),
            h('td', { className: 'num' }, time(d.last_seen)),
            h('td', {}, tag(...DEVICE_STATES[d.state]), d.state === 'synced' && h('div', { className: 'muted' }, time(d.config_at))),
            button('Xóa máy', async () => {
                if (!confirm(`Xóa máy ${d.code} của ${d.account.username}? Máy này phải đăng nhập lại.`)) return;
                await api('DELETE', `/accounts/${d.account.id}/devices/${d.id}`);
                toast('Đã xóa máy');
                await reload();
            }, 'danger')]), deviceFilter.q || deviceFilter.status ? 'Không có máy nào khớp.' : 'Chưa có máy nào đăng nhập.'),
        pager(data, (p) => showDevices(main, p)) || '');
}

// ------------------------------------------------------------------ gói
async function showPlans(main) {
    settings = await api('GET', '/settings');
    const cards = settings.plans_editable.map((key) => {
        const p = settings.plans[key];
        const num = (label, name, hint, min = 1) => field(label, `${key}.${name}`, p[name], { type: 'number', min, hint });
        return h('section', { className: 'card' }, h('h2', {}, `Gói ${p.name}`), h('div', { className: 'grid' },
            field('Tên hiện cho khách', `${key}.name`, p.name, { required: true, maxLength: 50 }),
            num('Số shop', 'max_shops', 'Mức điền sẵn khi tạo tài khoản'), num('Số máy', 'max_devices', 'Mức điền sẵn khi tạo tài khoản'),
            num('Ảnh mỗi sản phẩm', 'max_images', 'Tính cả ảnh đại diện, ít nhất 9', 9), num('Video mỗi sản phẩm', 'max_videos', 'Bỏ trống là không giới hạn')),
        h('label', { className: 'check' }, h('input', { type: 'checkbox', name: `${key}.multi_content`, checked: p.multi_content }), 'Được dùng nhiều tên, mô tả cho một sản phẩm'));
    });
    const box = track(form([...cards, h('section', { className: 'card' }, h('h2', {}, 'Khi mất mạng'),
        field('Số giờ được dùng tạm', 'offline_hours', settings.offline_hours, { type: 'number', min: 1, max: 720, required: true, hint: 'App không nối được máy chủ quá số giờ này thì dừng, tới khi có mạng lại' }))],
    'Lưu các gói', async (data) => {
        const plans = {};
        for (const [name, value] of Object.entries(data)) {
            const [key, part] = name.split('.');
            if (part) (plans[key] ??= {})[part] = part.startsWith('max_') && value !== null ? Number(value) : value;
        }
        settings = await api('PUT', '/plans', { plans, offline_hours: Number(data.offline_hours) });
        delete box.dataset.dirty;
        toast('Đã lưu các gói');
    }));
    box.classList.add('sticky-save');
    main.replaceChildren(h('h1', {}, 'Gói'), h('p', { className: 'muted' }, 'Ảnh, video, nhiều tên áp dụng ngay cho mọi khách của gói. Số shop và số máy chỉ áp cho tài khoản tạo mới hoặc đổi gói; khách cũ sửa trong Tài khoản. Ô để trống là không giới hạn.'), box);
}
