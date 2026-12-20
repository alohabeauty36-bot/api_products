'use strict';
// Nhật ký: ai gọi API nào, gặp lỗi gì, lỗi bên trong máy chủ, file log trên hosting.

const logFilter = { q: '', status: '', days: '1' };
let logTimer;

/** Tên dễ hiểu của từng API. */
function apiName(r) {
    if (r.source === 'admin') return 'Trang quản trị';
    const at = (r.route ? `/${r.route}` : r.path ?? '').replace(/^\/v1/, '');
    const names = [[/^\/auth\/login$/, 'Đăng nhập'], [/^\/auth\/logout$/, 'Đăng xuất'], [/^\/me$/, 'Kiểm tra tài khoản, nhận cài đặt'], [/^\/products$/, 'Đồng bộ kho'],
        [/^\/products\/[^/]+\/media$/, 'Lấy link ảnh, video'], [/^\/app\/latest$/, 'Hỏi bản mới'], [/^\/app\/errors$/, 'App báo lỗi']];
    return names.find(([re]) => re.test(at))?.[1] ?? 'Địa chỉ không có';
}

function callState(r) {
    if (r.source === 'client' && !r.status) return tag('Không tới được máy chủ', 'bad');
    if (r.status >= 500) return tag('Máy chủ lỗi', 'bad');
    if (r.status >= 400) return tag('Bị từ chối', 'warn');
    return tag('Thành công', 'ok');
}

/** Mã lỗi nghĩa là gì và nên làm gì. */
const CODE_HELP = {
    INVALID_CREDENTIALS: 'Khách gõ sai tên hoặc mật khẩu. Khách quên thì đặt mật khẩu mới trong Tài khoản.',
    TOKEN_INVALID: 'Phiên đăng nhập cũ: khách vừa đăng nhập lại, đổi mật khẩu, hoặc bạn đã xóa máy. Khách đăng nhập lại là được.',
    ACCOUNT_LOCKED: 'Tài khoản đang bị bạn khóa. Mở lại trong Tài khoản, tab Quản lý.',
    ACCOUNT_EXPIRED: 'Tài khoản hết hạn. Gia hạn trong Tài khoản.',
    DEVICE_LIMIT: 'Khách dùng thêm máy khi đã đủ số máy. Xóa máy cũ hoặc tăng số máy trong Tài khoản.',
    APP_OUTDATED: 'App cũ hơn phiên bản tối thiểu bạn đặt trong Hệ thống. Khách cài bản mới.',
    RATE_LIMITED: 'Gõ sai mật khẩu quá nhiều lần nên phải chờ vài phút. Lặp lại nhiều từ một địa chỉ lạ có thể là dò mật khẩu.',
    NOT_FOUND: 'Sản phẩm không còn trong kho hoặc địa chỉ không có. Khách bấm Đồng bộ kho.',
    INVALID_INPUT: 'Dữ liệu gửi lên không đúng. Nếu lặp lại từ app thì app và máy chủ đang lệch phiên bản.',
    OFFLINE: 'Máy khách mất mạng, hoặc hosting không trả lời kịp. Nhiều khách cùng bị một lúc thì kiểm tra hosting.',
    BAD_RESPONSE: 'Máy chủ trả về thứ không phải dữ liệu, thường là trang báo lỗi hoặc trang chặn của hosting.',
    SERVER_ERROR: 'Lỗi bên trong máy chủ. Xem tab Lỗi máy chủ.',
    NEEDS_UPDATE: 'Đã chép bản mới lên hosting nhưng chưa cập nhật bảng. Mở /cai-dat để cập nhật.',
    SIGNATURE_INVALID: 'Gọi bằng token của khách nhưng không có khóa của máy đó. Khách cài lại Windows thì đăng nhập lại là được. Lặp lại từ IP lạ là có người lấy được token: xóa máy đó và chặn IP.',
    REQUEST_REPLAYED: 'Có nơi chép lại gói tin cũ để gửi lần nữa. Máy chủ đã từ chối. Lặp lại nhiều thì chặn IP.',
    CLOCK_SKEW: 'Đồng hồ máy khách sai giờ. App tự chỉnh theo giờ máy chủ và gọi lại.',
    OTP_REQUIRED: 'Đăng nhập quản trị đúng mật khẩu, đang chờ mã xác minh. Không phải bạn thì đổi mật khẩu ngay.',
    OTP_INVALID: 'Đúng mật khẩu quản trị nhưng sai mã xác minh. Không phải bạn thì đổi mật khẩu ngay.',
    IP_BLOCKED: 'Địa chỉ này đang bị chặn. Bỏ chặn trong Quản lý API, tab IP bị chặn.',
    IP_NOT_ALLOWED: 'Có người mở trang quản trị từ nơi không nằm trong danh sách cho phép.',
    API_DISABLED: 'API này đang tắt trong Quản lý API.',
    TOO_LARGE: 'Gói tin lớn bất thường. App không gửi lớn như vậy, thường là người dò quét.',
    DRIVE_ERROR: 'Không đọc được thư mục Google Drive. Kiểm tra quyền chia sẻ của thư mục và khóa Google.',
};
const codeHelp = (code) => CODE_HELP[code] ?? (/^HTTP_5/.test(code) ? 'Hosting trả lỗi trước khi tới phần mềm của bạn: quá tải, hết tài nguyên hoặc đang bảo trì. Xem mục lỗi trong trang quản lý hosting.' : '');
const duration = (ms) => (ms >= 1000 ? `${(ms / 1000).toLocaleString('vi-VN', { maximumFractionDigits: 1 })} giây` : `${ms} ms`);
const clock = (iso) => new Date(iso).toLocaleString('vi-VN', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });

function callRow(r, withUser = true) {
    return { open: () => callDialog(r), cells: [num(clock(r.created_at)),
        withUser && h('td', {}, r.username || h('span', { className: 'muted' }, 'Chưa đăng nhập'), sub(r.device)),
        h('td', {}, link(apiName(r), () => callDialog(r)), sub(`${r.method} ${r.path}`)),
        h('td', { className: 'wide' }, callState(r), r.message && sub(r.message)), h('td', { className: `num${r.ms >= 3000 ? ' slow' : ''}` }, duration(r.ms))].filter(Boolean) };
}

const facts = (rows) => h('dl', { className: 'details' }, rows.filter(([, v]) => v !== '' && v !== null && v !== undefined).map(([k, v]) => [h('dt', {}, k), h('dd', {}, v)]));

function callDialog(r) {
    const dlg = dialog(apiName(r), { note: `${r.method} ${r.path}` });
    const help = r.status === 0 || r.status >= 400 ? codeHelp(r.code) : '';
    dlg.body.append(h('div', {}, help && h('p', { className: 'notice' }, help), facts([['Kết quả', callState(r)], ['Mã trả về', r.status || 'Không có'], ['Mã lỗi', r.code && h('code', {}, r.code)],
        [r.source === 'client' ? 'Chi tiết kỹ thuật' : 'Câu khách thấy', r.message], ['Lúc', clock(r.created_at)], ['Mất', duration(r.ms)], ['Khách', r.username || 'Chưa đăng nhập'],
        ['Mã máy', r.device && h('code', {}, r.device)], ['Bản app', r.app_version], ['Địa chỉ IP', r.ip],
        ['Nguồn', { app: 'Máy chủ ghi lại', client: 'App báo lại khi có mạng', admin: 'Trang quản trị' }[r.source]]]),
    h('div', { className: 'bar end' }, r.ip && r.status >= 400 && button('Chặn IP này', async () => {
        if (!(await ask(`Chặn ${r.ip}?`, 'Mọi máy trên địa chỉ này không gọi được máy chủ, kể cả khách thật dùng chung mạng.', 'Chặn địa chỉ', true))) return;
        await api('POST', '/security/blocks', { ip: r.ip, reason: `${r.code || `HTTP ${r.status}`} lúc ${clock(r.created_at)}`, minutes: null });
        toast('Đã chặn địa chỉ');
    }, 'danger'), r.account_id && button('Mở tài khoản này', async () => { dlg.close(); await accountDialog(r.account_id, async () => {}); }))));
}

async function showLogs(main, tab) {
    clearInterval(logTimer);
    const go = (q, status = '') => { Object.assign(logFilter, { q, status }); open('logs', 'luot-goi'); };
    const period = h('select', { ariaLabel: 'Khoảng thời gian', onchange: (e) => { logFilter.days = e.target.value; open('logs', view.current); } },
        [['1', '24 giờ qua'], ['7', '7 ngày qua'], ['30', '30 ngày qua']].map(([v, t]) => h('option', { value: v }, t)));
    period.value = logFilter.days;
    const guard = (box, fill) => async () => {
        try { await fill(); } catch (err) { box.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };

    const calls = h('div');
    const fillCalls = guard(calls, async () => {
        const list = await listBox({ path: '/logs', filter: logFilter, search: 'Tìm khách, mã máy, địa chỉ API, mã lỗi, IP', nested: true,
            states: [['', 'Tất cả', 'total'], ['error', 'Có lỗi', 'error'], ['client', 'Không tới được máy chủ', 'client'], ['slow', 'Chậm trên 3 giây', 'slow'], ['admin', 'Trang quản trị', 'admin']],
            heads: ['Lúc', 'Khách', 'API', 'Kết quả', 'Mất'], empty: 'Chưa có lượt gọi nào trong khoảng thời gian này.', row: (r) => callRow(r) });
        const live = h('input', { type: 'checkbox', checked: true });
        calls.replaceChildren(...list.nodes);
        calls.querySelector('.search').after(h('label', { className: 'check live' }, live, h('span', {}, 'Tự cập nhật 10 giây một lần')));
        logTimer = setInterval(() => {
            if (live.checked && !document.hidden && !calls.hidden && !document.querySelector('dialog') && list.page() === 1) list.load(1).catch(() => {});
        }, 10000);
    });

    let summary;
    const getSummary = () => (summary ??= api('GET', `/logs/summary?days=${logFilter.days}`));
    const bad = (n, all) => h('td', { className: `num${n ? ' slow' : ''}` }, n, n > 0 && sub(`${Math.max(1, Math.round((n / all) * 100))}%`));
    const part = (heads, rows, empty) => { const box = h('div'); return { box, load: guard(box, async () => { box.replaceChildren(table(heads, rows(await getSummary()), empty)); }) }; };
    const none = 'Chưa có lượt gọi nào trong khoảng thời gian này.';
    const users = part(['Khách', 'Số lượt gọi', 'Lỗi', 'Số máy', 'Trung bình', 'Gần nhất'], (s) => s.users.map((u) => ({ open: () => go(u.username), cells: [
        link(u.username || 'Chưa đăng nhập', () => go(u.username)), num(u.calls), bad(u.errors, u.calls), num(u.devices), num(duration(u.ms)), num(clock(u.last_at))] })), none);
    const codes = part(['Lỗi', 'Nên làm gì', 'Số lần', 'Số khách', 'Gần nhất'], (s) => s.errors.map((e) => ({ open: () => go(e.code, 'error'), cells: [
        h('td', {}, link(e.code || `HTTP ${e.status}`, () => go(e.code, 'error')), sub(e.message)), h('td', { className: 'wide' }, codeHelp(e.code)), num(e.calls), num(e.users), num(clock(e.last_at))] })), 'Không có lượt gọi nào bị lỗi.');
    const routes = part(['API', 'Số lượt gọi', 'Lỗi', 'Trung bình', 'Chậm nhất', 'Gần nhất'], (s) => s.routes.map((r) => [
        h('td', {}, h('strong', {}, r.source === 'client' ? 'App không gọi được' : apiName(r)), sub(r.route && `${r.method} /${r.route}`)), num(r.calls), bad(r.errors, r.calls), num(duration(r.ms)),
        h('td', { className: `num${r.max_ms >= 3000 ? ' slow' : ''}` }, duration(r.max_ms)), num(clock(r.last_at))]), none);

    const server = h('div');
    const { items: errors } = await api('GET', '/server-errors');
    const drawServer = () => server.replaceChildren(h('p', { className: 'muted' }, 'Lỗi trong mã hoặc cấu hình của máy chủ. Cùng một lỗi được gộp thành một dòng. Bấm Đã xử lý để bỏ khỏi danh sách, lỗi xảy ra lại thì hiện lại.'),
        table(['Lỗi', 'Số lần', 'Xảy ra khi', 'Gần nhất', ''], errors.map((e) => ({ open: () => errorDialog(e), cells: [
            h('td', { className: 'wide' }, link(e.message.split('\n')[0].slice(0, 160), () => errorDialog(e)), sub(e.place)), num(e.count), h('td', {}, e.path, sub(e.username)), num(clock(e.last_at)),
            h('td', { className: 'act' }, button('Đã xử lý', async () => {
                await api('DELETE', `/server-errors/${e.id}`);
                errors.splice(errors.indexOf(e), 1);
                view.count('may-chu', errors.length);
                drawServer();
                toast('Đã bỏ lỗi khỏi danh sách');
            }))] })), 'Máy chủ không có lỗi nào.'));
    drawServer();

    const files = h('div');
    const fillFiles = async (name = '') => guard(files, async () => {
        const d = await api('GET', `/log-files?${new URLSearchParams({ name })}`);
        if (!d.files.length) { files.replaceChildren(h('div', { className: 'card' }, h('p', { className: 'muted' }, 'Hosting chưa có file log nào. File chỉ xuất hiện khi máy chủ gặp lỗi.'))); return; }
        const size = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
        const pick = h('select', { ariaLabel: 'File log', onchange: (e) => fillFiles(e.target.value) }, d.files.map((f) => h('option', { value: f.name }, `${f.name}, ${size(f.size)}, ${time(f.updated_at)}`)));
        pick.value = d.name;
        files.replaceChildren(h('div', { className: 'bar files' }, pick, h('p', { className: 'muted' }, d.cut ? 'Chỉ hiện phần mới nhất của file. Mật khẩu, token đã được che.' : 'Mới nhất ở trên. Mật khẩu, token đã được che.')),
            table(['Lúc', 'Mức', 'Nội dung'], d.entries.map((e) => [num(e.at), tag({ error: 'Lỗi', critical: 'Nặng', emergency: 'Nặng', alert: 'Nặng', warning: 'Cảnh báo' }[e.level] ?? e.level, e.level === 'warning' ? 'warn' : 'bad'),
                h('td', { className: 'wide' }, e.detail.trim() || e.title.length > 200 ? h('details', {}, h('summary', {}, e.title.length > 200 ? `${e.title.slice(0, 200)}...` : e.title), h('pre', {}, `${e.title}\n${e.detail.trim()}`)) : e.title)]), 'File này trống.'));
    })();

    const view = tabs([{ key: 'luot-goi', label: 'Lượt gọi API', panel: calls, load: fillCalls }, { key: 'nguoi-dung', label: 'Theo khách', panel: users.box, load: users.load },
        { key: 'loai-loi', label: 'Theo lỗi', panel: codes.box, load: codes.load }, { key: 'api', label: 'Theo API', panel: routes.box, load: routes.load },
        { key: 'may-chu', label: 'Lỗi máy chủ', count: errors.length, panel: server }, { key: 'file-log', label: 'File log', panel: files, load: () => fillFiles() }], tab, (key) => setTab('logs', key));
    main.replaceChildren(pageHead('Nhật ký', `Giữ ${settings.log_days} ngày. Không ghi mật khẩu hay nội dung khách gửi lên.`, period), view.bar, calls, users.box, codes.box, routes.box, server, files);
}

function errorDialog(e) {
    const dlg = dialog('Lỗi máy chủ', { tall: true, note: e.place });
    const text = `${e.kind}\n${e.message}\ntại ${e.place}\nkhi ${e.path}\nlần đầu ${e.first_at}, gần nhất ${e.last_at}, ${e.count} lần\n\n${e.trace}`;
    dlg.body.append(h('div', {}, h('p', { className: 'notice error' }, e.message), facts([['Xảy ra khi', e.path], ['Khách', e.username], ['Số lần', e.count], ['Lần đầu', clock(e.first_at)], ['Gần nhất', clock(e.last_at)], ['Loại', h('code', {}, e.kind)]]),
        h('h2', {}, 'Đường đi của lỗi'), h('pre', {}, e.trace), h('div', { className: 'foot' }, h('div', { className: 'bar' }, h('span', { className: 'muted' }, 'Chép lại để gửi người sửa code'), button('Chép chi tiết', async () => {
            await navigator.clipboard.writeText(text);
            toast('Đã chép');
        }, 'primary')))));
}

/** Nhật ký của một khách, hiện trong cửa sổ tài khoản. */
function accountLogs(id) {
    const box = h('div');
    const load = async () => {
        try {
            const d = await api('GET', `/logs?account=${id}&days=30`);
            box.replaceChildren(h('p', { className: 'muted' }, d.total ? `${d.counts.total} lượt gọi trong 30 ngày, ${d.counts.error} lượt lỗi. Dưới đây là ${d.items.length} lượt gần nhất.` : 'Khách này chưa gọi máy chủ lần nào trong 30 ngày.'),
                ...(d.total ? [table(['Lúc', 'API', 'Kết quả', 'Mất'], d.items.map((r) => callRow(r, false)), '')] : []));
        } catch (err) { box.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };
    return { box, load };
}
