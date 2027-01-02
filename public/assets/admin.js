'use strict';
// Khung trang quản trị: đăng nhập, thanh bên, Tổng quan, Tài khoản, Hệ thống.

const app = document.getElementById('app');
let settings = {};

const PAGES = {
    home: ['Tổng quan', 'home', (m) => showHome(m)],
    accounts: ['Tài khoản', 'users', (m) => showAccounts(m)], posts: ['Lượt đăng', 'upload', (m, tab) => showPosts(m, tab)], revenue: ['Doanh thu', 'money', (m, tab) => showRevenue(m, tab)], devices: ['Máy khách', 'device', (m) => showDevices(m)], plans: ['Gói', 'plan', (m) => showPlans(m)],
    app: ['Cài đặt app', 'sliders', (m, tab) => showAppSettings(m, tab)],
    products: ['Sản phẩm', 'box', (m) => showProducts(m)], batches: ['Đợt nội dung', 'layers', (m) => showBatches(m)],
    store: ['Bán lẻ', 'money', (m, tab) => showStore(m, tab)],
    website: ['Website', 'globe', (m, tab) => showWebsite(m, tab)], zalo: ['Zalo Mini App', 'chat', (m, tab) => showZalo(m, tab)],
    settings: ['Hệ thống', 'server', (m, tab) => showSettings(m, tab)], apis: ['Quản lý API', 'shield', (m, tab) => showApis(m, tab)], logs: ['Nhật ký', 'log', (m, tab) => showLogs(m, tab)],
};
/** Quyền cần có để mở trang; trang không có trong đây chỉ chủ (toàn quyền) mở được. */
const PAGE_NEEDS = { home: [], products: ['products'], batches: ['products'], store: ['orders', 'catalog', 'report'] };
const can = (permission) => !settings.permissions || settings.permissions.includes(permission);
const canOpen = (page) => !settings.permissions || PAGE_NEEDS[page]?.length === 0 || Boolean(PAGE_NEEDS[page]?.some(can));
const MENU = [['', ['home']], ['Khách hàng', ['accounts', 'posts', 'revenue', 'devices', 'plans']], ['Phần mềm', ['app', 'apis', 'logs', 'settings']], ['Kho hàng', ['products', 'batches']], ['Bán hàng', ['store', 'website', 'zalo']]];

// ------------------------------------------------------------------ đăng nhập
function brand() {
    return h('div', { className: 'brand' }, h('img', { src: 'assets/logo.png', alt: '', width: 40, height: 40 }), h('div', {}, h('strong', {}, 'App Shoppe'), h('span', {}, 'Trang quản trị')));
}

function showLogin() {
    const password = field('Mật khẩu', 'password', '', { type: 'password', required: true, autocomplete: 'current-password' });
    const input = password.querySelector('input');
    const peek = h('button', { type: 'button', className: 'icon', ariaLabel: 'Hiện hoặc ẩn mật khẩu', title: 'Hiện hoặc ẩn mật khẩu', onclick: () => { input.type = input.type === 'password' ? 'text' : 'password'; } }, icon('eye'));
    const wrap = h('div', { className: 'peek' }, peek);
    input.before(wrap);
    wrap.prepend(input);
    const otp = h('div', { hidden: true });       // chỉ hiện khi tài khoản bật xác minh 2 bước
    const box = form([field('Tên đăng nhập', 'username', '', { required: true, autocomplete: 'username', autocapitalize: 'none' }), password, otp], 'Đăng nhập', async (data) => {
        try {
            setToken((await api('POST', '/login', data)).token);
        } catch (err) {
            if (err.code === 'OTP_REQUIRED') {
                otp.replaceChildren(otpField());
                otp.hidden = false;
                otp.querySelector('input').focus();
                return;
            } else if (err.code === 'OTP_INVALID') {
                err.input = otp.querySelector('input');
                err.input.value = '';
            }
            throw err;
        }
        await start();
    });
    box.addEventListener('input', () => { delete box.dataset.dirty; });      // đóng trang đăng nhập không cần hỏi lại
    app.replaceChildren(h('div', { className: 'login' }, h('aside', {}, brand(), h('p', {}, 'Quản lý khách hàng, kho sản phẩm và cài đặt của mọi app đang chạy.')),
        h('main', {}, h('h1', {}, 'Đăng nhập'), box)));
    app.querySelector('input').focus();
}

// ------------------------------------------------------------------ chuyển trang
let route = '';
/** Mở trang; tab của trang nằm trong địa chỉ (#app/dang-theo-nhip) nên nút Quay lại và tải lại trang vẫn đúng chỗ. */
async function open(page, tab = '') {
    if (!(await leavePage())) { history.replaceState(null, '', `#${route}`); return; }
    setRoute(page, tab);
    clearInterval(logTimer);
    app.classList.remove('menu-open');
    document.title = `${PAGES[page][0]} | App Shoppe`;
    watchOrders.paint();
    document.querySelectorAll('aside nav a').forEach((a) => (a.dataset.page === page ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current')));
    const main = document.querySelector('main');
    try {
        await PAGES[page][2](main, tab);
        main.scrollTop = 0;
    } catch (err) {
        if (token) main.replaceChildren(pageHead(PAGES[page][0]), h('p', { className: 'notice error' }, err.message), button('Thử lại', () => open(page, tab)));
    }
}
function setRoute(page, tab = '') {
    route = tab ? `${page}/${tab}` : page;
    if (location.hash !== `#${route}`) history.pushState(null, '', `#${route}`);
}
/** Đổi tab trong trang: cập nhật địa chỉ, không thêm bước cho nút Quay lại. */
function setTab(page, tab) {
    route = `${page}/${tab}`;
    history.replaceState(null, '', `#${route}`);
}
const parseRoute = () => {
    const [page, tab = ''] = decodeURIComponent(location.hash.slice(1)).split('/');
    return PAGES[page] && canOpen(page) ? [page, tab] : ['home', ''];
};
addEventListener('popstate', () => { if (token && location.hash !== `#${route}`) open(...parseRoute()); });

async function start() {
    settings = await api('GET', '/settings');
    const item = (key) => h('a', { href: `#${key}`, onclick: (e) => { e.preventDefault(); open(key); } }, icon(PAGES[key][1]), PAGES[key][0]);
    const nav = h('nav', {}, MENU.map(([title, keys]) => [title, keys.filter(canOpen)]).filter(([, keys]) => keys.length).map(([title, keys]) => [title && h('h2', {}, title), keys.map((k) => { const a = item(k); a.dataset.page = k; return a; })]));
    const out = h('button', { type: 'button', className: 'out', onclick: async () => {
        if (!(await leavePage())) return;
        try { await api('POST', '/logout'); } catch { /* phiên đã hết: vẫn thoát */ }
        setToken('');
        showLogin();
    } }, icon('logout'), 'Đăng xuất');
    app.replaceChildren(h('div', { className: 'shell' },
        h('aside', {}, h('div', { className: 'side-top' }, brand(), h('button', { type: 'button', className: 'icon menu', ariaLabel: 'Mở menu', onclick: () => app.classList.toggle('menu-open') }, icon('menu'))), nav, out),
        h('div', { className: 'page' }, settings.setup_open && h('p', { className: 'notice error banner' },
            'Trang cài đặt đang mở cho mọi người. Xóa trống dòng SETUP_KEY= trong file .env trên hosting để đóng lại.'),
        settings.needs_update && h('p', { className: 'notice error banner' }, 'Cơ sở dữ liệu chưa cập nhật theo bản mới, app của khách đang không nối được. Điền SETUP_KEY trong file .env, mở trang /cai-dat, bỏ trống tên và mật khẩu rồi bấm Cài đặt.'),
        h('main', {}))));
    watchOrders.start();
    await open(...parseRoute());
}

// ------------------------------------------------------------------ tổng quan
const storeFacts = (w, fact) => [w.new > 0 && fact(w.new, 'đơn bán lẻ chờ xác nhận', () => { Object.assign(storeFilter, { q: '', status: 'new' }); open('store', 'don-hang'); }, 'warn'),
    w.owed > 0 && can('orders') && fact(w.owed, 'đơn đã hủy, chưa hoàn tiền khách', () => { Object.assign(storeFilter, { q: '', status: 'owed' }); open('store', 'don-hang'); }, 'bad'),
    w.unmatched > 0 && fact(w.unmatched, 'khoản chuyển khoản cần xử lý', () => { Object.assign(payFilter, { q: '', status: 'unmatched' }); open('revenue', 'chuyen-khoan'); }, 'bad'),
    w.low + w.out > 0 && can('catalog') && fact(w.low + w.out, `hàng bán lẻ sắp hết hoặc đã hết`, () => { Object.assign(retailFilter, { q: '', status: w.low ? 'low' : 'out' }); open('store', 'san-pham'); }, 'warn')];

/** Tổng quan của nhân viên: việc đang chờ và xác minh 2 bước của chính họ. */
async function showStaffHome(main) {
    const w = await api('GET', '/store/waiting');
    const fact = (n, text, run, cls = '') => h('button', { type: 'button', className: cls, onclick: run }, h('b', {}, n.toLocaleString('vi-VN')), text);
    const facts = clean(storeFacts(w, fact)).filter((_, i, all) => can('orders') || all[i].textContent.includes('hàng bán lẻ'));
    const redraw = () => open('home');
    main.replaceChildren(pageHead('Tổng quan'), facts.length ? h('div', { className: 'facts' }, facts) : h('p', { className: 'notice ok' }, 'Không có việc nào đang chờ.'),
        h('div', { className: 'card' }, h('div', { className: 'option' }, h('div', {}, h('strong', {}, 'Xác minh 2 bước'), h('p', { className: 'muted' }, settings.two_step ? 'Đang bật. Đăng nhập cần mật khẩu và mã trên điện thoại.' : 'Chưa bật. Bật để lộ mật khẩu cũng không ai vào được bằng tài khoản của bạn.')),
            settings.two_step ? button('Tắt', () => otpDialog('Tắt xác minh 2 bước', 'Tắt', async (otp) => { await api('DELETE', '/security/two-step', { otp }); settings.two_step = false; await redraw(); }), 'danger')
                : button('Bật xác minh 2 bước', async () => setupTwoStep(await api('POST', '/security/two-step'), redraw), 'primary'))));
}

async function showHome(main) {
    if (settings.permissions) { await showStaffHome(main); return; }
    const [w, soon, devices, missing, calls, server, posts] = await Promise.all([api('GET', '/store/waiting'), api('GET', '/accounts?status=soon'), api('GET', '/devices'), api('GET', '/products?status=missing'), api('GET', '/logs?days=1'), api('GET', '/server-errors'), api('GET', '/posts/summary?days=7')]);
    const go = (page, filter, status) => () => { Object.assign(filter, { q: '', status }); open(page); };
    const fact = (n, text, run, cls = '') => h('button', { type: 'button', className: cls, onclick: run }, h('b', {}, n.toLocaleString('vi-VN')), text);
    const a = soon.counts, d = devices.counts, p = missing.counts;
    const reload = () => open('home');
    const left = (iso) => Math.max(0, Math.ceil((new Date(iso) - Date.now()) / 864e5));
    main.replaceChildren(pageHead('Tổng quan'), ...(settings.two_step ? [] : [h('div', { className: 'notice act' }, h('span', {}, 'Trang này mới chỉ có mật khẩu bảo vệ. Bật xác minh 2 bước để lộ mật khẩu cũng không ai vào được.'), button('Bật ngay', () => open('apis', 'hai-buoc')))]), ...backupNotice(),
        h('div', { className: 'facts' }, storeFacts(w, fact),
            fact(a.active, 'khách đang dùng', go('accounts', accountFilter, '')),
            fact(a.expired, 'khách đã hết hạn', go('accounts', accountFilter, 'expired'), a.expired ? 'bad' : ''),
            fact(d.waiting + d.unsupported, 'máy chưa nhận cài đặt', go('devices', deviceFilter, d.unsupported > d.waiting ? 'unsupported' : 'waiting'), d.waiting + d.unsupported ? 'warn' : ''),
            fact(p.ready, 'sản phẩm đăng được', go('products', productFilter, 'ready')),
            fact(posts.counts.posted, 'sản phẩm khách đăng trong 7 ngày', () => { postFilter.days = '7'; open('posts'); }),
            fact(calls.counts.error, 'lượt gọi lỗi trong 24 giờ', () => { Object.assign(logFilter, { q: '', status: 'error', days: '1' }); open('logs', 'luot-goi'); }, calls.counts.error ? 'warn' : ''),
            fact(server.items.length, 'lỗi máy chủ chưa xử lý', () => open('logs', 'may-chu'), server.items.length ? 'bad' : '')),
        h('div', { className: 'two' },
            h('section', {}, h('h2', {}, 'Hết hạn trong 7 ngày tới'), table(['Khách', 'Gói', 'Còn lại', ''], soon.items.slice(0, 8).map((x) => ({ open: () => accountDialog(x.id, reload), cells: [
                h('td', {}, link(x.username, () => accountDialog(x.id, reload)), sub(x.full_name)), x.plan_name, num(`${left(x.expires_at)} ngày`),
                h('td', { className: 'act' }, button('Gia hạn', () => accountDialog(x.id, reload, 'gia-han')))] })), 'Không có khách nào sắp hết hạn.')),
            h('section', {}, h('h2', {}, 'Sản phẩm cần bổ sung'), table(['Sản phẩm', 'Còn thiếu'], missing.items.slice(0, 8).map((x) => ({ open: () => productDialog(x.id, reload), cells: [
                link(x.name || x.id, () => productDialog(x.id, reload)), x.problems[0]] })), p.total ? 'Mọi sản phẩm đều đăng được.' : 'Kho chưa có sản phẩm nào.'))));
}

// ------------------------------------------------------------------ sao lưu
const BACKUP_DAYS = 7;
const backupAge = () => (settings.backup_at ? Math.floor((Date.now() - new Date(settings.backup_at)) / 864e5) : null);

/** Nhắc ở Tổng quan khi chưa sao lưu lần nào hoặc đã lâu. */
function backupNotice() {
    const age = backupAge();
    if (age !== null && age < BACKUP_DAYS) return [];
    return [h('div', { className: 'notice act' }, h('span', {}, `${age === null ? 'Bạn chưa tải bản sao lưu nào từ trang này.' : `Bản sao lưu gần nhất đã ${age} ngày.`} Hosting hỏng mà không có bản sao lưu thì mất đơn hàng, khách và điểm.`), button('Sao lưu ngay', () => open('settings', 'sao-luu')))];
}

function backupForm() {
    const last = h('p', {});
    const paint = () => last.replaceChildren(settings.backup_at ? tag(`Lần gần nhất: ${time(settings.backup_at)}`, backupAge() < BACKUP_DAYS ? 'ok' : 'warn') : tag('Chưa sao lưu lần nào', 'warn'));
    paint();
    const box = form(clean([last, h('p', { className: 'muted' }, `Tải về một file zip gồm toàn bộ dữ liệu và khóa mã hóa. Nên làm mỗi tuần và trước khi lên bản mới, cất ở máy tính và thêm một nơi khác. Quá ${BACKUP_DAYS} ngày thì Tổng quan nhắc.`),
        h('div', { className: 'grid' }, field('Mật khẩu của file', 'backup_password', '', { type: 'password', required: true, minLength: 12, maxLength: 100, autocomplete: 'new-password', hint: 'Từ 12 ký tự. Quên mật khẩu này thì không ai mở được file' }),
            field('Gõ lại mật khẩu của file', 'again', '', { type: 'password', required: true, autocomplete: 'new-password' }),
            field('Mật khẩu đăng nhập trang này', 'password', '', { type: 'password', required: true, autocomplete: 'current-password', hint: 'Để chắc người tải là bạn' }), settings.two_step && otpField()),
        h('details', {}, h('summary', {}, 'Mở file và khôi phục'), h('ol', { className: 'steps' }, h('li', {}, 'Mở file zip bằng 7-Zip hoặc WinRAR. Trình mở zip có sẵn của Windows không đọc được kiểu khóa này.'),
            h('li', {}, 'Làm theo file HUONG-DAN.txt bên trong. Khôi phục sẽ thay hết dữ liệu đang có trên hosting.')))]), 'Tải bản sao lưu', async ({ again, ...data }) => {
        if (again !== data.backup_password) throw Object.assign(new Error('Hai lần gõ mật khẩu của file không giống nhau. Gõ lại.'), { input: box.elements.again });
        const blob = await api('POST', '/backup', data);
        const a = h('a', { href: URL.createObjectURL(blob), download: `sao-luu-app-shoppe-${new Date().toLocaleDateString('sv-SE')}.zip` });
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 60000);
        settings.backup_at = new Date().toISOString();
        box.reset();
        delete box.dataset.dirty;
        paint();
        toast('Đã tải bản sao lưu. Mở thử file để chắc mật khẩu đúng.');
    });
    box.addEventListener('input', () => { delete box.dataset.dirty; });      // không có gì để lưu nên không báo "chưa lưu"
    return box;
}

// ------------------------------------------------------------------ tài khoản
const accountFilter = { q: '', status: '' };

function accountState(a) {
    if (a.locked) return tag('Đang khóa', 'bad');
    if (a.permissions) return tag('Nhân viên');
    if (a.expired) return tag('Hết hạn', 'bad');
    if (a.expires_at && new Date(a.expires_at) - Date.now() < 7 * 864e5) return tag('Sắp hết hạn', 'warn');
    return tag('Đang dùng', 'ok');
}

const showAccounts = (main) => listPage(main, {
    title: 'Tài khoản', path: '/accounts', filter: accountFilter, search: 'Tìm tên đăng nhập, họ tên, ghi chú',
    actions: (reload) => button('Thêm tài khoản', () => accountDialog(null, reload), 'primary'),
    states: [['', 'Tất cả', 'total'], ['soon', 'Hết hạn trong 7 ngày', 'soon'], ['expired', 'Đã hết hạn', 'expired'], ['locked', 'Đang khóa', 'locked']],
    heads: ['Khách', 'Gói', 'Số shop', 'Số máy', 'Dùng đến', 'Trạng thái'], empty: 'Chưa có tài khoản nào. Bấm Thêm tài khoản để tạo.',
    row: (a, reload) => ({ open: () => accountDialog(a.id, reload), cells: [
        h('td', {}, link(a.username, () => accountDialog(a.id, reload)), sub([a.full_name, a.note].filter(Boolean).join(', '))), tag(a.plan_name, a.plan === 'vip' ? 'vip' : ''),
        num(a.limits.max_shops ? `${a.shops_count} / ${a.limits.max_shops}` : a.shops_count), num(a.max_devices ? `${a.devices_count} / ${a.max_devices}` : a.devices_count), num(day(a.expires_at) || 'Không có hạn'), accountState(a)] }),
});

async function accountDialog(id, reload, tab = 'thong-tin') {
    const base = settings.plans.standard;
    const a = id ? await api('GET', `/accounts/${id}`) : { plan: 'standard', limits: { max_shops: base.max_shops }, max_devices: base.max_devices };
    const dlg = dialog(id ? a.username : 'Thêm tài khoản', { tall: Boolean(id), note: id && `${a.full_name ? `${a.full_name}, ` : ''}gói ${a.plan_name}, ${a.expires_at ? `dùng đến ${day(a.expires_at)}` : 'không có hạn'}` });
    const refresh = async () => { dlg.close(); await reload(); await accountDialog(id, reload, view.current); };
    const planOptions = Object.entries(settings.plans).map(([k, p]) => [k, p.name]);
    const defaultDay = new Date(Date.now() + 30 * 864e5).toLocaleDateString('sv-SE');
    // Quyền trên trang quản trị, chỉ hiện với gói Quản trị
    const perms = Object.entries(settings.staff_permissions).map(([key, p]) => checkbox(p.name, `perm_${key}`, a.permissions?.includes(key) ?? false, p.about));
    const permBox = h('div', { hidden: !a.permissions }, perms);
    const access = h('div', { hidden: a.plan !== 'admin' }, field('Quyền trên trang quản trị', 'access', a.permissions ? 'staff' : 'full', { options: [['full', 'Toàn quyền'], ['staff', 'Nhân viên, chỉ các việc được tích']], onchange: (e) => { permBox.hidden = e.target.value !== 'staff'; },
        hint: 'Toàn quyền xem được mọi khách, đổi được tài khoản nhận tiền. Nhân viên không đăng nhập được vào app Windows' }), permBox);
    const confirm = h('div', { hidden: true }, h('p', { className: 'muted' }, 'Tài khoản này vào được trang quản trị, nên cần chắc người đang sửa là bạn.'), h('div', { className: 'grid' }, clean([
        field('Mật khẩu bạn đang dùng để đăng nhập', 'confirm_password', '', { type: 'password', required: true, autocomplete: 'current-password' }), settings.two_step && otpField()])));
    const info = form([h('div', { className: 'grid' },
        field('Tên đăng nhập', 'username', a.username, { required: true, maxLength: 100, autocomplete: 'off', autocapitalize: 'none', hint: 'Chữ không dấu, hoặc email' }),
        field(id ? 'Đặt mật khẩu mới' : 'Mật khẩu', 'password', '', { required: !id, minLength: 8, maxLength: 72, autocomplete: 'off', hint: id ? 'Bỏ trống để giữ mật khẩu cũ' : 'Từ 8 ký tự' }),
        field('Họ tên', 'full_name', a.full_name, { maxLength: 150 }),
        field('Gói', 'plan', a.plan, { options: planOptions, onchange: (e) => {
            const p = settings.plans[e.target.value];
            info.elements.max_shops.value = p.max_shops ?? '';
            info.elements.max_devices.value = p.max_devices ?? '';
            access.hidden = e.target.value !== 'admin';
            if (!id) info.elements.expires_at.value = access.hidden ? defaultDay : '';     // tài khoản quản trị không hết hạn theo tháng
        } }),
        field('Số shop', 'max_shops', a.limits.max_shops, { type: 'number', min: 1, placeholder: 'Không giới hạn' }),
        field('Số máy', 'max_devices', a.max_devices, { type: 'number', min: 1, placeholder: 'Không giới hạn' }),
        field('Dùng đến hết ngày', 'expires_at', id ? isoDay(a.expires_at) : defaultDay, { type: 'date', hint: 'Bỏ trống là không có hạn' }),
        field('Ghi chú', 'note', a.note, { maxLength: 1000, hint: 'Chỉ bạn thấy' })), access, confirm], id ? 'Lưu thông tin' : 'Tạo tài khoản', async (data) => {
        const picked = Object.keys(settings.staff_permissions).filter((key) => data[`perm_${key}`]);
        if (data.plan === 'admin') data.permissions = data.access === 'staff' ? picked : null;
        if (confirm.hidden) { delete data.confirm_password; delete data.otp; }
        for (const key of Object.keys(data)) if (key === 'access' || key.startsWith('perm_')) delete data[key];
        for (const k of ['max_shops', 'max_devices']) data[k] = data[k] === null ? null : Number(data[k]);
        if (data.password === null) delete data.password;
        if (id && data.expires_at === (isoDay(a.expires_at) || null)) delete data.expires_at;
        await api(id ? 'PATCH' : 'POST', id ? `/accounts/${id}` : '/accounts', data);
        dlg.close();
        toast(id ? 'Đã lưu thông tin' : 'Đã tạo tài khoản');
        await reload();
    });
    // Khớp AccountController::raisesAdmin: chỉ hỏi khi lần lưu này cho ai đó đường vào trang quản trị
    const askOwner = () => {
        const e = info.elements;
        const now = [...perms.keys()].map((i) => perms[i].querySelector('input').checked);
        const was = Object.keys(settings.staff_permissions).map((key) => a.permissions?.includes(key) ?? false);
        const staff = e.access.value === 'staff';
        const changed = staff !== Boolean(a.permissions) || (staff && String(now) !== String(was));
        confirm.hidden = e.plan.value !== 'admin' || Boolean(id && a.plan === 'admin' && !e.password.value && !changed);
        confirm.querySelectorAll('input').forEach((el) => { el.disabled = confirm.hidden; });
    };
    info.addEventListener('input', askOwner);
    askOwner();
    if (!id) { dlg.body.append(info); return; }

    const renew = accountRenew(a, refresh);
    const devices = h('div', {}, table(['Máy', 'Bản app', 'Dùng gần nhất', ''], a.devices.map((d) => [
        h('td', {}, h('code', {}, d.code), sub(d.name)), d.app_version, num(time(d.last_seen)), h('td', { className: 'act' }, button('Xóa máy', async () => {
            if (!(await ask(`Xóa máy ${d.code}?`, 'Máy này phải đăng nhập lại mới dùng tiếp được.', 'Xóa máy', true))) return;
            await api('DELETE', `/accounts/${id}/devices/${d.id}`);
            toast('Đã xóa máy');
            await refresh();
        }, 'danger'))]), 'Chưa đăng nhập máy nào.'));
    const row = (title, text, ...actions) => h('div', { className: 'option' }, h('div', {}, h('strong', {}, title), h('p', { className: 'muted' }, text)), actions);
    const manage = h('div', {},
        row('Cài đặt app riêng', 'Khách này dùng cài đặt chung và cài đặt của gói, trừ các mục bạn đặt riêng.', button('Mở cài đặt riêng', async () => {
            dlg.close();
            settingScope = `account:${id}`;
            await open('app');
        })),
        a.locked ? row('Mở khóa', 'Khách đăng nhập và dùng lại được ngay.', button('Mở khóa tài khoản', async () => {
            await api('PATCH', `/accounts/${id}`, { locked: false });
            toast('Đã mở khóa tài khoản');
            await refresh();
        })) : row('Khóa', 'App của khách dừng trong vòng 30 phút. Dữ liệu được giữ nguyên.', button('Khóa tài khoản', async () => {
            await api('PATCH', `/accounts/${id}`, { locked: true });
            toast('Đã khóa tài khoản');
            await refresh();
        })),
        row('Xóa hẳn', 'Mất tài khoản, danh sách máy và cài đặt riêng. Không lấy lại được.', button('Xóa tài khoản', async () => {
            if (!(await ask(`Xóa tài khoản ${a.username}?`, 'Không lấy lại được. Muốn tạm ngừng thì dùng Khóa tài khoản.', 'Xóa tài khoản', true))) return;
            await api('DELETE', `/accounts/${id}`);
            dlg.close();
            toast('Đã xóa tài khoản');
            await reload();
        }, 'danger')));
    const logs = accountLogs(id);
    const posts = accountPosts(id);
    const over = a.limits.max_shops !== null && a.shops.length > a.limits.max_shops;
    const view = dlg.tabs([{ key: 'thong-tin', label: 'Thông tin', panel: info }, a.plan !== 'admin' && { key: 'gia-han', label: 'Gia hạn', panel: renew },
        { key: 'may', label: 'Máy đang dùng', count: a.devices.length, panel: devices }, { key: 'shop', label: over ? 'Shop (vượt gói)' : 'Shop', count: a.shops.length, panel: accountShops(a, refresh) },
        { key: 'luot-dang', label: 'Lượt đăng', panel: posts.box, load: posts.load }, { key: 'nhat-ky', label: 'Nhật ký', panel: logs.box, load: logs.load }, { key: 'quan-ly', label: 'Quản lý', panel: manage }], tab);
}

// ------------------------------------------------------------------ hệ thống
/** Kho VIP: tài khoản dịch vụ Google và thư mục VIP gốc riêng tư. */
function vipDrive(s, reload) {
    const file = h('input', { type: 'file', accept: '.json,application/json', className: 'file' });
    file.addEventListener('change', async () => {
        const f = file.files[0];
        if (!f) return;
        try {
            if (f.size > 20000) throw new Error('File quá lớn, không phải file khóa JSON của tài khoản dịch vụ.');
            await api('PUT', '/settings/google', { service_account: await f.text() });
            toast('Đã cài tài khoản dịch vụ');
            await reload();
        } catch (err) {
            toast(err.message, true);
        } finally {
            file.value = '';
        }
    });
    const pick = (text, cls = '') => button(text, () => file.click(), cls);
    const result = h('div');
    const account = s.google_sa_email
        ? h('div', { className: 'option' }, h('div', {}, h('strong', {}, 'Tài khoản dịch vụ'), h('p', {}, h('code', {}, s.google_sa_email)), h('p', { className: 'muted' }, 'Chia sẻ thư mục VIP gốc cho email này, quyền Người xem.')),
            h('div', { className: 'bar' }, button('Chép email', async () => { await navigator.clipboard.writeText(s.google_sa_email); toast('Đã chép email'); }), pick('Đổi file'),
                button('Gỡ', async () => {
                    if (!(await ask('Gỡ tài khoản dịch vụ?', 'Máy chủ thôi đọc được kho VIP. Khách VIP chỉ đăng bằng ảnh thường tới khi cài lại.', 'Gỡ', true))) return;
                    await api('PUT', '/settings/google', { service_account: '' });
                    toast('Đã gỡ');
                    await reload();
                }, 'danger')))
        : h('div', { className: 'option' }, h('div', {}, h('strong', {}, 'Tài khoản dịch vụ'), h('p', { className: s.google_sa_broken ? 'notice' : 'muted' }, s.google_sa_broken
            ? 'Không đọc được tài khoản đã cài, có thể do file storage/app/khoa-ma-hoa.php bị thay. Tải lại file JSON.' : 'Chưa cài. Tải file JSON lấy từ Google Cloud lên đây.')), pick('Tải file JSON lên', 'primary'));
    const folder = form([field('Thư mục VIP gốc', 'vip_folder', s.vip_folder_id && `https://drive.google.com/drive/folders/${s.vip_folder_id}`, { placeholder: 'https://drive.google.com/drive/folders/...',
        hint: 'Trong đó mỗi sản phẩm một thư mục, tên giống thư mục sản phẩm ở kho thường. Quyền truy cập chung để Bị hạn chế' })], 'Lưu thư mục', async (data) => {
        await api('PUT', '/settings/google', { vip_folder: data.vip_folder ?? '' });
        toast('Đã lưu thư mục VIP');
        await reload();
    }, [s.google_sa_email && s.vip_folder_id && button('Kiểm tra kho VIP', async () => {
        const r = await api('POST', '/settings/google/check');
        result.replaceChildren(r.link_open
            ? h('p', { className: 'notice' }, 'Thư mục VIP gốc đang mở bằng đường liên kết: ai có link cũng xem được. Trên Drive, đổi Quyền truy cập chung về Bị hạn chế.')
            : h('p', { className: 'notice ok' }, `Đọc được thư mục VIP gốc. ${r.link_open === null ? '' : 'Thư mục không mở bằng link. '}Có ${r.folders.length} thư mục sản phẩm${r.folders.length ? `: ${r.folders.slice(0, 8).join(', ')}${r.folders.length > 8 ? '...' : ''}` : ''}.`));
    })]);
    return h('div', { className: 'after' }, h('h2', {}, 'Kho VIP'),
        h('p', { className: 'muted' }, 'Thư mục riêng tư, chỉ máy chủ đọc được. Khách VIP tải ảnh, video qua máy chủ nên không ai có link Drive. Tốn băng thông hosting.'),
        h('ol', { className: 'steps' }, h('li', {}, 'Trên Google Cloud, cùng dự án có khóa Google: IAM & Admin → Service Accounts → Create service account. Không cần cấp vai trò nào.'),
            h('li', {}, 'Mở tài khoản vừa tạo → Keys → Add key → Create new key → JSON. Tải file về rồi tải lên ở dưới. Giữ file như mật khẩu.'),
            h('li', {}, 'Trên Drive, chia sẻ thư mục VIP gốc cho email của tài khoản dịch vụ, quyền Người xem. Quyền truy cập chung để Bị hạn chế.'),
            h('li', {}, 'Dán link thư mục VIP gốc, lưu, bấm Kiểm tra kho VIP. Rồi mở từng sản phẩm bấm Đọc lại thư mục.')),
        account, file, result, folder);
}

async function showSettings(main, tab) {
    settings = await api('GET', '/settings');
    const s = settings;
    const part = (children, text, done) => {
        const box = form(children, text, async (data) => {
            settings = await api('PUT', '/settings', data);
            delete box.dataset.dirty;
            toast(done);
        });
        return box;
    };
    const contact = part([h('div', { className: 'narrow-form' }, field('Cách liên hệ với bạn', 'contact', s.contact, { maxLength: 200, placeholder: 'Zalo 09xx xxx xxx', hint: 'Hiện ở trang đăng nhập của app và trong câu báo khi tài khoản hết hạn hoặc bị khóa' }))], 'Lưu liên hệ', 'Đã lưu liên hệ');
    const release = part([h('div', { className: 'grid' }, field('Số phiên bản mới', 'app_version', s.app_version, { placeholder: '0.19.0' }),
        field('Bắt buộc từ phiên bản', 'min_version', s.min_version, { placeholder: 'Không bắt buộc', hint: 'App cũ hơn số này phải cài bản mới mới dùng tiếp' })),
    field('Link tải file zip', 'app_url', s.app_url, { type: 'url', placeholder: 'https://', hint: 'Khách mở được mà không cần đăng nhập' }),
    field('Mã SHA256 của file zip', 'app_sha256', s.app_sha256, { maxLength: 64, className: 'code', hint: 'Lấy trên Windows: certutil -hashfile AppShoppe-windows.zip SHA256' }),
    field('Nội dung thay đổi', 'app_notes', s.app_notes, { type: 'textarea', hint: 'Mỗi dòng một ý, khách đọc trước khi cập nhật' })], 'Phát hành', 'Đã lưu bản phát hành');
    const drive = h('div', {}, h('h2', {}, 'Kho thường'), h('p', {}, s.google_api_key_set ? tag('Đã có khóa Google', 'ok') : tag('Chưa có khóa Google', 'warn')),
        h('p', { className: 'muted' }, s.google_api_key_set ? 'Máy chủ đọc được ảnh, video từ thư mục Google Drive của từng sản phẩm.'
            : 'Điền GOOGLE_API_KEY trong file .env trên hosting để máy chủ đọc được thư mục Google Drive. Chưa có khóa thì dán link từng file trong sản phẩm.'),
        vipDrive(s, () => open('settings', 'google-drive')));
    const notices = await noticeEditor();
    const backup = backupForm();
    const test = testDataBox(() => view.show('sao-luu'));
    const card = h('div', { className: 'card' }, contact, release, drive, notices.box, backup, test.box);
    const view = tabs([{ key: 'lien-he', label: 'Liên hệ', panel: contact }, { key: 'thong-bao', label: 'Thông báo cho khách', count: notices.live, panel: notices.box },
        { key: 'phat-hanh', label: 'Bản phát hành', panel: release }, { key: 'google-drive', label: 'Google Drive', panel: drive }, { key: 'sao-luu', label: 'Sao lưu', panel: backup },
        { key: 'du-lieu-test', label: 'Xóa dữ liệu test', panel: test.box }], tab, (key) => { setTab('settings', key); if (key === 'du-lieu-test') test.load(); });
    if (view.current === 'du-lieu-test') test.load();
    main.replaceChildren(pageHead('Hệ thống'), view.bar, card);
}

/** Thông báo cho khách: app hiện thành dải trên cùng cửa sổ, khách bấm Đã đọc thì ẩn. */
async function noticeEditor() {
    const d = await api('GET', '/notices');
    const list = h('div', { className: 'notices' });
    const opts = (map) => Object.entries(map);
    const row = (n = { level: 'info', target: 'all', until: null, text: '' }) => {
        const item = h('fieldset', { className: 'notice-item' }, h('input', { type: 'hidden', name: 'id', value: n.id ?? '' }),
            field('Nội dung', 'text', n.text, { type: 'textarea', required: true, maxLength: 500, placeholder: 'Ví dụ: Tối nay 22h-23h máy chủ bảo trì, app vẫn dùng được, chỉ chưa đồng bộ kho.' }),
            h('div', { className: 'grid' }, field('Mức', 'level', n.level, { options: opts(d.levels) }), field('Gửi cho', 'target', n.target, { options: opts(d.targets) }),
                field('Tự ẩn sau ngày', 'until', n.until ?? '', { type: 'date', hint: n.expired ? 'Đã quá ngày, khách không còn thấy' : 'Bỏ trống là hiện tới khi bạn xóa' })),
            h('div', { className: 'bar end' }, button('Xóa thông báo này', () => { item.remove(); box.dataset.dirty = '1'; }, 'danger')));
        return item;
    };
    list.append(...d.items.map(row));
    const add = button('Thêm thông báo', () => {
        if (list.children.length >= d.max) { toast(`Tối đa ${d.max} thông báo. Xóa bớt thông báo cũ rồi thêm.`, true); return; }
        list.append(row());
        list.lastElementChild.querySelector('textarea').focus();
    });
    const box = form([h('p', { className: 'muted' }, 'App hiện thông báo thành dải trên cùng cửa sổ, nhận trong vòng 30 phút. Khách bấm Đã đọc thì thông báo đó ẩn trên máy họ; sửa nội dung thì khách thấy lại.'),
        list, h('div', { className: 'bar' }, add)], 'Lưu thông báo', async () => {
        const items = [...list.children].map((el) => {
            const v = (name) => el.querySelector(`[name=${name}]`).value.trim();
            return { id: v('id') ? Number(v('id')) : null, text: v('text'), level: v('level'), target: v('target'), until: v('until') || null };
        });
        await api('PUT', '/notices', { items });
        delete box.dataset.dirty;
        toast(items.length ? 'Đã lưu thông báo, app nhận trong vòng 30 phút' : 'Đã xóa hết thông báo');
        await open('settings', 'thong-bao');
    });
    return { box, live: d.items.filter((n) => !n.expired).length };
}

// ------------------------------------------------------------------ chạy
addEventListener('DOMContentLoaded', () => {
    if (!token) { showLogin(); return; }
    start().catch((err) => {
        if (token) app.replaceChildren(h('main', { className: 'card narrow' }, h('p', { className: 'notice error' }, err.message), button('Thử lại', () => location.reload())));
    });
});
