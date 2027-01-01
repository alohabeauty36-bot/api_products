'use strict';
// Quản lý API và bảo mật: bật tắt, giới hạn tốc độ, chống tấn công, IP bị chặn, phiên đăng nhập, xác minh 2 bước, tự kiểm tra.

const AUTH_TAGS = { none: ['Không cần đăng nhập', ''], signed: ['Đăng nhập và chữ ký của máy', 'ok'], zalo: ['Người mua đăng nhập', 'ok'], web: ['Người mua đăng nhập trên website', 'ok'], admin: ['Phiên quản trị', 'ok'] };

/** "Chrome trên Windows" từ chuỗi trình duyệt gửi lên. */
function browserName(agent) {
    const find = (list) => list.find(([re]) => re.test(agent))?.[1];
    const app = find([[/Edg\//, 'Edge'], [/OPR\//, 'Opera'], [/coc_coc/i, 'Cốc Cốc'], [/Firefox\//, 'Firefox'], [/Chrome\//, 'Chrome'], [/Safari\//, 'Safari']]);
    const os = find([[/Windows/, 'Windows'], [/Android/, 'Android'], [/iPhone|iPad/, 'iPhone, iPad'], [/Mac OS/, 'macOS'], [/Linux/, 'Linux']]);
    return app ? `${app}${os ? ` trên ${os}` : ''}` : agent.slice(0, 40) || 'Không rõ';
}

async function showApis(main, tab) {
    const [list, first] = await Promise.all([api('GET', '/apis'), api('GET', '/security')]);
    let s = first;
    const keep = (key) => () => open('apis', key);

    // ---------------------------------------------------------------- danh sách API
    const apis = h('div');
    const drawApis = (items) => apis.replaceChildren(table(['API', 'Cách bảo vệ', 'Giới hạn', '24 giờ qua', 'Trạng thái'], items.map((a) => ({ open: () => apiDialog(a, drawApis), cells: [
        h('td', {}, link(a.name, () => apiDialog(a, drawApis)), sub(a.key === 'v1/admin' ? 'Mọi địa chỉ /v1/admin' : a.key.replace(' ', ' /'))), tag(...AUTH_TAGS[a.auth]),
        num(`${a.limit.toLocaleString('vi-VN')} lượt/phút`, sub(a.per === 'ip' ? 'mỗi địa chỉ IP' : 'mỗi khách')),
        num(`${a.calls.toLocaleString('vi-VN')} lượt`, (a.errors > 0 || a.limited > 0) && sub([a.errors && `${a.errors} lỗi`, a.limited && `${a.limited} quá nhanh`].filter(Boolean).join(', '))),
        a.enabled ? tag('Đang mở', 'ok') : tag('Đang tắt', 'bad')] })), ''));
    drawApis(list.items);

    // ---------------------------------------------------------------- chống tấn công
    const v = s.settings;
    const number = (label, name, unit, min, max, hint) => h('label', {}, h('span', {}, label), h('div', { className: 'value' }, h('input', { name, type: 'number', min, max, required: true, value: v[name] }), h('span', {}, unit)), h('small', {}, hint));
    const guard = form([
        checkbox('App phải ký từng lượt gọi bằng khóa riêng của máy', 'require_signature', v.require_signature, 'Lấy được token hay chép lại gói tin cũng không gọi được API. Cần app từ bản 0.20.0, app cũ hơn sẽ được yêu cầu cập nhật'),
        checkbox('Chỉ đưa ảnh kho cho shop được đăng', 'require_shop', v.require_shop, 'App phải gửi mã một shop đã khai và còn trong số shop của gói mới lấy được link ảnh, video. Sửa app để bỏ bước khai shop cũng không lấy được ảnh. Chỉ bật khi mọi khách đã lên app 0.21.0, app cũ hơn sẽ không đăng được sản phẩm kho'),
        checkbox('Tự chặn địa chỉ IP gọi sai liên tục', 'auto_block', v.auto_block, 'Dò mật khẩu, token giả, quét địa chỉ. Khách đã đăng nhập đúng và người mua trên Mini App dùng chung mạng không bị ảnh hưởng'),
        h('div', { className: 'grid' }, number('Chặn khi gọi sai', 'block_after', 'lần trong 10 phút', 10, 10000, 'Đặt quá thấp dễ chặn nhầm khách chung mạng'), number('Chặn trong', 'block_minutes', 'phút', 1, 10080, 'Hết giờ tự mở lại'),
            number('App để không quá', 'token_days', 'ngày', 1, 365, 'Quá hạn thì khách đăng nhập lại. Còn dùng thì không bị hỏi'), number('Trang quản trị để không quá', 'admin_idle_minutes', 'phút', 5, 720, 'Quá hạn thì tự thoát. Dài nhất 12 giờ một phiên')),
        field('Chỉ mở trang quản trị từ các địa chỉ IP', 'admin_ips', v.admin_ips.join('\n'), { type: 'textarea', className: 'code short', placeholder: 'Để trống là mở từ mọi nơi', hint: `Mỗi dòng một địa chỉ. Bạn đang dùng ${s.my_ip}. Mạng gia đình hay đổi IP, chỉ nên dùng khi có IP cố định. Lỡ tự khóa thì đặt lại bằng trang /cai-dat` })],
    'Lưu chống tấn công', async (data) => {
        for (const k of ['block_after', 'block_minutes', 'token_days', 'admin_idle_minutes']) data[k] = Number(data[k]);
        data.admin_ips = (data.admin_ips ?? '').split('\n').map((x) => x.trim()).filter(Boolean);
        if (data.require_shop && !v.require_shop && !(await ask('Bắt app gửi mã shop khi lấy ảnh kho?', 'Khách dùng app cũ hơn 0.21.0 sẽ không đăng được sản phẩm kho tới khi cập nhật. Xem bản app của từng máy ở mục Máy khách.', 'Bật', true))) return;
        if (!data.require_signature && v.require_signature && !(await ask('Tắt chữ ký của app?', 'Ai lấy được token của khách sẽ gọi được API từ máy khác. Chỉ tắt tạm khi khách chưa kịp lên bản 0.20.0.', 'Tắt chữ ký', true))) return;
        s = await api('PUT', '/security', data);
        Object.assign(v, s.settings);
        delete guard.dataset.dirty;
        toast('Đã lưu');
        drawChecks();
    });

    // ---------------------------------------------------------------- IP bị chặn
    const blocks = h('div');
    const drawBlocks = () => {
        blocks.replaceChildren(h('div', { className: 'bar spread gap' }, h('p', { className: 'muted' }, 'Chặn tay: không vào được gì cả. Tự chặn: khách đã đăng nhập và người mua trên Mini App vẫn dùng được.'), button('Chặn một địa chỉ', () => blockDialog((r) => { s = r; drawBlocks(); }), 'primary')),
            table(['Địa chỉ IP', 'Lý do', 'Từ lúc', 'Đến', ''], s.blocks.map((b) => [h('td', {}, h('code', {}, b.ip), h('div', {}, tag(b.auto ? 'Tự chặn' : 'Chặn tay', b.auto ? 'warn' : ''))), h('td', { className: 'wide' }, b.reason || 'Không ghi'), num(time(b.created_at)), num(b.until ? time(b.until) : 'Tới khi bỏ chặn'),
                h('td', { className: 'act' }, button('Bỏ chặn', async () => { s = await api('DELETE', `/security/blocks/${b.id}`); drawBlocks(); toast('Đã bỏ chặn'); }))]), 'Không có địa chỉ nào bị chặn.'));
        view?.count('ip', s.blocks.length);
    };

    // ---------------------------------------------------------------- phiên đăng nhập
    const sessions = h('div');
    const drawSessions = () => sessions.replaceChildren(h('h2', {}, 'Đang đăng nhập trang quản trị'), table(['Nơi đăng nhập', 'Địa chỉ IP', 'Đăng nhập lúc', 'Dùng gần nhất', ''], s.sessions.map((x) => [
        h('td', {}, browserName(x.agent), sub(x.username)), h('code', {}, x.ip), num(time(x.created_at)), num(time(x.last_used_at)),
        h('td', { className: 'act' }, x.current ? tag('Bạn đang dùng', 'ok') : button('Cho thoát', async () => { s = await api('DELETE', `/security/sessions/${x.id}`); drawSessions(); toast('Đã cho thoát'); }, 'danger'))]), ''),
    h('div', { className: 'card after' }, h('div', { className: 'option' }, h('div', {}, h('strong', {}, `${s.app_sessions.toLocaleString('vi-VN')} máy khách đang đăng nhập`), h('p', { className: 'muted' }, 'Nghi có người lấy được phiên của khách thì cho mọi app đăng nhập lại. Lẻ từng máy: vào Máy khách.')),
        button('Đăng xuất mọi app', async () => {
            if (!(await ask('Đăng xuất mọi app?', `${s.app_sessions} máy phải gõ lại mật khẩu mới dùng tiếp được. Lượt đăng đang chờ của khách được giữ nguyên.`, 'Đăng xuất mọi app', true))) return;
            s = await api('DELETE', '/security/app-sessions');
            drawSessions();
            toast('Đã đăng xuất mọi app');
        }, 'danger'))));

    // ---------------------------------------------------------------- xác minh 2 bước
    const two = h('div', { className: 'card' });
    const drawTwo = () => {
        if (s.two_step) {
            two.replaceChildren(h('p', {}, tag('Đang bật', 'ok')), h('p', {}, 'Đăng nhập trang quản trị cần mật khẩu và mã trên điện thoại.'),
                h('p', { className: s.recovery_left < 3 ? 'notice' : 'muted' }, `Còn ${s.recovery_left} mã dự phòng. Hết mã hoặc đổi điện thoại thì tắt rồi bật lại.`), button('Tắt xác minh 2 bước', () => otpDialog('Tắt xác minh 2 bước', 'Tắt', async (otp) => {
                    s = await api('DELETE', '/security/two-step', { otp });
                    settings.two_step = false;
                    drawTwo();
                    drawChecks();
                    toast('Đã tắt xác minh 2 bước');
                }), 'danger'));
            return;
        }
        two.replaceChildren(h('p', {}, tag('Chưa bật', 'bad')), h('p', {}, 'Lộ mật khẩu là người khác vào được trang này, khóa khách và đổi cài đặt trên mọi app. Bật xác minh 2 bước thì họ còn cần điện thoại của bạn.'),
            h('p', { className: 'muted' }, 'Cần ứng dụng Google Authenticator hoặc Microsoft Authenticator trên điện thoại.'), button('Bật xác minh 2 bước', async () => setupTwoStep(await api('POST', '/security/two-step'), keep('hai-buoc')), 'primary'));
    };

    // ---------------------------------------------------------------- tự kiểm tra
    const checks = h('div');
    const extra = [];
    const drawChecks = () => {
        const all = [...s.checks, ...extra];
        const bad = all.filter((c) => !c.ok);
        checks.replaceChildren(h('p', { className: bad.length ? 'notice' : 'notice ok' }, bad.length ? `${bad.length} mục cần xử lý.` : 'Mọi mục đều đạt.'),
            h('div', { className: 'card checks' }, [...bad, ...all.filter((c) => c.ok)].map((c) => h('div', { className: 'option' }, h('div', {}, h('strong', {}, c.title), !c.ok && h('p', { className: 'muted' }, c.help)), tag(c.ok ? 'Đạt' : 'Cần xử lý', c.ok ? 'ok' : 'bad')))));
        view?.count('kiem-tra', bad.length);
    };
    // Thử mở các file mật từ ngoài như người lạ: hosting cấu hình sai thì sẽ lộ
    const probe = async () => {
        const base = location.href.replace(/quan-tri.*$/, '');
        const leaks = [];
        for (const path of ['.env', 'composer.json', 'storage/app/khoa-ma-hoa.php', 'storage/logs/laravel.log', '.git/config']) {
            const res = await fetch(base + path, { cache: 'no-store', redirect: 'manual' }).catch(() => null);
            if (res?.ok && !(await res.text()).startsWith('<!DOCTYPE')) leaks.push(path);
        }
        extra.push({ ok: !leaks.length, title: 'File mật không mở được từ bên ngoài', help: `Đang mở được: ${leaks.join(', ')}. Trỏ Document Root của tên miền vào thư mục public, rồi đổi mật khẩu MySQL vì có thể đã lộ.` });
        drawChecks();
    };

    let view;
    const card = h('div', { className: 'card' }, guard);
    view = tabs([{ key: 'danh-sach', label: 'Danh sách API', panel: apis }, { key: 'chong-tan-cong', label: 'Chống tấn công', panel: card }, { key: 'ip', label: 'IP bị chặn', panel: blocks },
        { key: 'phien', label: 'Phiên đăng nhập', panel: sessions }, { key: 'hai-buoc', label: 'Xác minh 2 bước', panel: two }, { key: 'kiem-tra', label: 'Kiểm tra bảo mật', panel: checks }], tab, (key) => setTab('apis', key));
    drawBlocks();
    drawSessions();
    drawTwo();
    drawChecks();
    main.replaceChildren(pageHead('Quản lý API', 'Bật tắt, giới hạn từng API và bảo vệ dữ liệu của khách.'), view.bar, apis, card, blocks, sessions, two, checks);
    probe();
}

function apiDialog(a, done) {
    const dlg = dialog(a.name, { note: a.about });
    const on = checkbox('Đang mở', 'enabled', a.enabled, a.off ? `Khi tắt: ${a.off_warning}` : 'API này không tắt được.');
    on.querySelector('input').disabled = !a.off;
    dlg.body.append(form([on, h('label', {}, h('span', {}, 'Giới hạn tốc độ'), h('div', { className: 'value' }, h('input', { name: 'limit', type: 'number', min: 1, max: 10000, required: true, value: a.limit }), h('span', {}, `lượt mỗi phút, tính theo ${a.per === 'ip' ? 'địa chỉ IP' : 'từng khách'}`)), h('small', {}, `Mức có sẵn: ${a.default_limit}. Đặt quá thấp thì khách dùng bình thường cũng bị chặn`)),
        a.off && field('Câu khách thấy khi tắt', 'message', a.message, { maxLength: 300, placeholder: 'Chức năng này đang tạm ngừng. Thử lại sau.' })], 'Lưu', async (data) => {
        const enabled = a.off ? data.enabled : true;
        if (a.enabled && !enabled && !(await ask(`Tắt API ${a.name}?`, a.off_warning, 'Tắt API', true))) return;
        const r = await api('PUT', '/apis', { key: a.key, enabled, limit: Number(data.limit), message: data.message ?? '' });
        dlg.close();
        done(r.items);
        toast('Đã lưu, có hiệu lực ngay');
    }));
}

function blockDialog(done) {
    const dlg = dialog('Chặn một địa chỉ IP', { note: 'Lấy địa chỉ trong Nhật ký, bấm vào lượt gọi đáng ngờ.' });
    dlg.body.append(form([field('Địa chỉ IP', 'ip', '', { required: true, maxLength: 45, placeholder: '203.0.113.9', className: 'code' }),
        field('Chặn trong', 'minutes', '', { options: [['', 'Tới khi tôi bỏ chặn'], ['60', '1 giờ'], ['1440', '1 ngày'], ['10080', '7 ngày'], ['43200', '30 ngày']] }),
        field('Lý do', 'reason', '', { maxLength: 200, hint: 'Chỉ bạn thấy' })], 'Chặn địa chỉ', async (data) => {
        const r = await api('POST', '/security/blocks', { ...data, minutes: data.minutes ? Number(data.minutes) : null });
        dlg.close();
        done(r);
        toast('Đã chặn địa chỉ');
    }));
}

const otpField = (hint = 'Mã 6 số trên điện thoại, hoặc một mã dự phòng') => field('Mã xác minh', 'otp', '', { required: true, autocomplete: 'one-time-code', inputMode: 'numeric', maxLength: 20, className: 'code otp', hint });

function otpDialog(title, yes, run) {
    const dlg = dialog(title);
    dlg.body.append(form([otpField()], yes, async (data) => { await run(data.otp); dlg.close(); }));
    dlg.body.querySelector('input').focus();
}

/** Mã QR vẽ ngay trên trình duyệt, khóa không gửi qua dịch vụ nào khác. */
function qrImage(text, label = 'Mã QR để quét bằng ứng dụng xác minh') {
    const qr = qrcode(0, 'M');
    qr.addData(text);
    qr.make();
    const n = qr.getModuleCount();
    const c = h('canvas', { width: (n + 8) * 5, height: (n + 8) * 5, className: 'qr', role: 'img', ariaLabel: label });
    const g = c.getContext('2d');
    g.fillStyle = '#fff';
    g.fillRect(0, 0, c.width, c.height);
    g.fillStyle = '#000';
    for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) if (qr.isDark(y, x)) g.fillRect((x + 4) * 5, (y + 4) * 5, 5, 5);
    return c;
}

function setupTwoStep({ secret, uri }, done) {
    const dlg = dialog('Bật xác minh 2 bước');
    dlg.body.append(form([h('ol', { className: 'steps' }, h('li', {}, 'Mở Google Authenticator hoặc Microsoft Authenticator, chọn thêm tài khoản rồi quét mã này.'), h('li', {}, 'Nhập mã 6 số đang hiện trên điện thoại vào ô bên dưới.')),
        h('div', { className: 'qr-row' }, qrImage(uri), h('div', {}, h('p', { className: 'muted' }, 'Không quét được thì gõ khóa này vào ứng dụng:'), h('code', { className: 'secret' }, secret.match(/.{4}/g).join(' ')))), otpField('Mã 6 số, đổi 30 giây một lần')], 'Bật xác minh', async (data) => {
        const { recovery_codes: codes } = await api('PUT', '/security/two-step', { otp: data.otp });
        settings.two_step = true;
        dlg.close();
        const save = dialog('Lưu mã dự phòng', { note: 'Chỉ hiện một lần. Mất điện thoại thì dùng một mã này thay cho mã 6 số.' });
        save.body.append(h('div', {}, h('div', { className: 'codes' }, codes.map((c) => h('code', {}, c))), h('p', { className: 'notice' }, 'Chép ra giấy hoặc trình quản lý mật khẩu. Đừng để trong email hay trên máy dùng chung.'),
            h('div', { className: 'bar end' }, button('Chép tất cả', async () => { await navigator.clipboard.writeText(codes.join('\n')); toast('Đã chép'); }), button('Tôi đã lưu', async () => { save.close(); await done(); }, 'primary'))));
    }));
}
