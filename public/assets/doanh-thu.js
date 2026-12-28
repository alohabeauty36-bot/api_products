'use strict';
// Doanh thu: gia hạn theo tháng, khoản chuyển khoản SePay báo về, cài đặt thanh toán; tab Gia hạn trong cửa sổ khách.

const money = (n) => `${Number(n || 0).toLocaleString('vi-VN')}đ`;
const payFilter = { q: '', status: '' };
const PAY_STATES = { applied: ['Đã gia hạn', 'ok'], unmatched: ['Cần xử lý', 'warn'], store: ['Đơn bán lẻ', 'ok'], ignored: ['Đã bỏ qua', ''] };
const SOURCES = { bank: 'Chuyển khoản', admin: 'Bạn gia hạn' };

async function showRevenue(main, tab) {
    const [r, pay] = await Promise.all([api('GET', '/revenue'), api('GET', '/pay-settings')]);
    const reload = () => open('revenue', view.current);
    const now = r.months[0];
    const year = r.months.reduce((t, m) => t + m.amount, 0);

    const monthly = h('div', {},
        h('div', { className: 'facts static' }, h('div', {}, h('b', {}, money(now.amount)), 'tháng này'), h('div', {}, h('b', {}, money(r.months[1]?.amount)), 'tháng trước'),
            h('div', {}, h('b', {}, money(year)), '12 tháng'), h('div', { className: r.unmatched ? 'warn' : '' }, h('b', {}, r.unmatched), 'khoản chuyển khoản cần xử lý')),
        h('div', { className: 'two' },
            h('section', {}, h('h2', {}, 'Theo tháng'), table(['Tháng', 'Doanh thu', 'Chuyển khoản tự về', 'Bạn gia hạn', 'Lượt', 'Khách'], r.months.map((m) => [
                m.month.split('-').reverse().join('/'), num(money(m.amount)), num(money(m.bank)), num(money(m.admin)), num(m.count), num(m.accounts)]), '')),
            h('section', {}, h('h2', {}, 'Gia hạn gần đây'), table(['Lúc', 'Khách', 'Thêm', 'Số tiền'], r.recent.map((x) => [num(time(x.at)),
                h('td', {}, x.account_id ? link(x.username, () => accountDialog(x.account_id, reload, 'gia-han')) : `${x.username} (đã xóa)`, sub(SOURCES[x.source])),
                num(`${x.months} tháng`), num(money(x.amount))]), 'Chưa gia hạn lần nào.'))));

    const payments = h('div');
    const fillPayments = async () => {
        try {
            const box = await listBox({ path: '/payments', filter: payFilter, search: 'Tìm trong nội dung chuyển khoản', nested: true,
                states: [['', 'Tất cả', 'total'], ['unmatched', 'Cần xử lý', 'unmatched'], ['applied', 'Đã gia hạn', 'applied'], ['store', 'Đơn bán lẻ', 'store'], ['ignored', 'Đã bỏ qua', 'ignored']],
                heads: ['Lúc', 'Số tiền', 'Nội dung', 'Khách', 'Kết quả', ''], empty: pay.ready ? 'Chưa có khoản nào SePay báo về.' : 'Chưa bật thanh toán. Mở tab Cài đặt thanh toán.',
                row: (p, again) => [num(time(p.paid_at)), num(money(p.amount)), h('td', { className: 'wide' }, p.content, sub(p.bank_ref)),
                    p.account_id ? link(p.username || `#${p.account_id}`, () => accountDialog(p.account_id, reload, 'gia-han')) : '-',
                    h('td', {}, tag(...PAY_STATES[p.status]), sub(p.note)),
                    h('td', { className: 'act' }, p.status === 'ignored' && button('Khôi phục', async () => {
                        await api('POST', `/payments/${p.id}/restore`);
                        toast('Đã đưa về Cần xử lý');
                        await again();
                    }), p.status === 'unmatched' && [button('Gia hạn', () => applyPayment(p, again), 'primary'), button('Đơn bán lẻ', () => attachPayment(p, again)), button('Bỏ qua', async () => {
                        if (!(await ask(`Bỏ qua khoản ${money(p.amount)}?`, 'Dùng khi không phải tiền gia hạn hay tiền đơn bán lẻ. Bấm nhầm thì khôi phục lại được ở tab Đã bỏ qua.', 'Bỏ qua'))) return;
                        await api('DELETE', `/payments/${p.id}`);
                        toast('Đã bỏ qua khoản này');
                        await again();
                    })])] });
            payments.replaceChildren(h('p', { className: 'muted' }, 'Mọi khoản tiền vào tài khoản ngân hàng nối SePay. Khoản đúng mã khách và đúng giá thì tự gia hạn, đúng mã đơn DH thì ghi vào đơn bán lẻ; còn lại nằm ở Cần xử lý.'), ...box.nodes);
        } catch (err) { payments.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };

    const setup = paySettingsForm(pay, reload);
    const view = tabs([{ key: 'theo-thang', label: 'Theo tháng', panel: monthly }, { key: 'chuyen-khoan', label: 'Chuyển khoản', count: r.unmatched, panel: payments, load: fillPayments },
        { key: 'cai-dat', label: pay.ready ? 'Cài đặt thanh toán' : 'Cài đặt thanh toán (chưa bật)', panel: setup }], tab, (key) => setTab('revenue', key));
    main.replaceChildren(pageHead('Doanh thu', 'Tính từ các lần gia hạn: bạn bấm ở trang này, hoặc khách chuyển khoản và máy chủ tự gia hạn.'), view.bar, monthly, payments, setup);
}

/** Khoản chuyển khoản là tiền của một đơn bán lẻ, khách ghi thiếu hoặc sai nội dung. */
function attachPayment(p, reload) {
    const dlg = dialog(`Khoản ${money(p.amount)} là của đơn nào?`, { note: p.content });
    dlg.body.append(form([h('p', { className: 'muted' }, 'Đơn được ghi là đã thu tiền dù số tiền lệch, nên kiểm tra số tiền trước.'), h('div', { className: 'narrow-form' }, field('Mã đơn bán lẻ', 'order', p.content.match(/DH\s*(\d+)/i)?.[1].replace(/^/, 'DH') ?? '', { required: true, maxLength: 20, placeholder: 'DH2612284731' }))], 'Ghi vào đơn', async (data) => {
        await api('POST', `/payments/${p.id}/order`, data);
        dlg.close();
        toast('Đã ghi nhận tiền cho đơn');
        await reload();
    }));
}

/** Khoản chuyển khoản không khớp: chọn khách và số tháng. */
function applyPayment(p, reload) {
    const dlg = dialog(`Gia hạn từ khoản ${money(p.amount)}`, { note: p.content });
    dlg.body.append(form([h('div', { className: 'grid' },
        field('Tên đăng nhập của khách', 'username', p.username, { required: true, autocapitalize: 'none', hint: 'Đúng tên khách dùng để đăng nhập app' }),
        field('Thêm', 'months', '1', { options: [1, 2, 3, 6, 12].map((m) => [String(m), `${m} tháng`]) }))], 'Gia hạn', async (data) => {
        const found = await api('GET', `/accounts?${new URLSearchParams({ q: data.username })}`);
        const account = found.items.find((a) => a.username === data.username.trim().toLowerCase());
        if (!account) throw Object.assign(new Error(`Không có khách tên ${data.username}. Kiểm tra lại tên đăng nhập.`), { input: dlg.body.querySelector('[name=username]') });
        const r = await api('POST', `/payments/${p.id}/apply`, { account_id: account.id, months: Number(data.months) });
        dlg.close();
        toast(`Đã gia hạn ${account.username} đến ${day(r.expires_at)}`);
        await reload();
    }));
}

function paySettingsForm(pay, reload) {
    const months = pay.months;
    const plans = [['standard', settings.plans.standard.name], ['vip', settings.plans.vip.name]];
    const priceRows = plans.map(([key, name]) => h('tr', {}, h('th', {}, name), months.map((m) => h('td', {},
        h('input', { type: 'number', name: `price.${key}.${m}`, min: 0, step: 1000, value: pay.prices[key]?.[m] ?? '', placeholder: 'Không bán', ariaLabel: `Giá ${m} tháng gói ${name}` })))));
    const key = h('code', { className: 'secret' }, pay.webhook_key || 'Lưu cài đặt lần đầu để có khóa');
    const box = form([
        checkbox('Cho khách tự gia hạn bằng chuyển khoản', 'enabled', pay.enabled, 'App hiện số tài khoản, nội dung và bảng giá trong mục Tài khoản. Tiền về đúng thì tự cộng tháng.'),
        h('div', { className: 'grid' },
            field('Ngân hàng', 'bank_bin', pay.bank_bin, { options: [['', 'Chọn ngân hàng'], ...Object.entries(pay.banks).map(([bin, n]) => [bin, n])] }),
            field('Số tài khoản', 'account_no', pay.account_no, { inputMode: 'numeric', pattern: '[0-9]{4,20}', hint: 'Tài khoản đã nối với SePay' }),
            field('Tên chủ tài khoản', 'account_name', pay.account_name, { maxLength: 60, hint: 'Viết không dấu như trên thẻ' }),
            field('Tiền tố mã khách', 'prefix', pay.prefix, { required: true, pattern: '[A-Za-z]{2,6}', hint: `Khách ghi nội dung: ${pay.prefix}15 (15 là số của khách). Đặt giống "Tiền tố mã thanh toán" trên SePay` })),
        h('h3', {}, 'Bảng giá gia hạn (đồng)'),
        h('p', { className: 'muted' }, 'Khách phải chuyển đúng một trong các số tiền này mới tự gia hạn. Để trống là không bán mức đó.'),
        h('div', { className: 'table' }, h('table', { className: 'prices' }, h('thead', {}, h('tr', {}, h('th', {}, 'Gói'), months.map((m) => h('th', {}, `${m} tháng`)))), h('tbody', {}, priceRows))),
        h('h3', {}, 'Nối SePay'),
        h('ol', { className: 'steps' },
            h('li', {}, 'Đăng ký my.sepay.vn, thêm tài khoản ngân hàng ở trên.'),
            h('li', {}, 'Vào Cấu hình công ty, mục Cấu trúc mã thanh toán: tiền tố ', h('code', {}, pay.prefix), ', hậu tố là số.'),
            h('li', {}, 'Vào Webhooks, thêm webhook: sự kiện Có tiền vào, gọi tới địa chỉ ', h('code', {}, pay.webhook_url), ', kiểu xác thực API Key, dán khóa bên dưới, kiểu nội dung application/json.'),
            h('li', {}, 'Chuyển thử 1 lần với nội dung có mã khách rồi xem ở tab Chuyển khoản.')),
        h('div', { className: 'bar' }, h('span', {}, 'Khóa webhook: '), key, button('Đổi khóa', async () => {
            if (!(await ask('Đổi khóa webhook?', 'Khóa cũ thôi dùng được ngay. Nhớ dán khóa mới vào webhook trên SePay, nếu không tiền về sẽ không tự gia hạn.', 'Đổi khóa', true))) return;
            key.textContent = (await api('POST', '/pay-settings/key')).webhook_key;
            toast('Đã đổi khóa webhook');
        }))], 'Lưu cài đặt thanh toán', async (data) => {
        const prices = { standard: {}, vip: {} };
        for (const [name, value] of Object.entries(data)) {
            const m = name.match(/^price\.(\w+)\.(\d+)$/);
            if (m) { prices[m[1]][m[2]] = value === null ? null : Number(value); delete data[name]; }
        }
        await api('PUT', '/pay-settings', { ...data, enabled: Boolean(data.enabled), prices });
        delete box.dataset.dirty;
        toast('Đã lưu cài đặt thanh toán');
        await reload();
    });
    return box;
}

/** Tab Gia hạn trong cửa sổ khách: gia hạn kèm số tiền, mã chuyển khoản và QR để gửi khách, lịch sử. */
function accountRenew(a, refresh) {
    const priceOf = (m) => a.pay?.prices.find((p) => p.months === m)?.amount ?? '';
    const amount = field('Số tiền đã nhận (đồng)', 'amount', priceOf(1), { type: 'number', min: 0, step: 1000, hint: 'Để tính doanh thu. Tự điền theo bảng giá' });
    const renew = form([h('p', {}, a.expired ? `Đã hết hạn ngày ${day(a.expires_at)}. Gia hạn tính từ hôm nay.` : a.expires_at ? `Đang dùng đến ${day(a.expires_at)}. Gia hạn cộng thêm vào ngày này.` : 'Đang không có hạn. Gia hạn sẽ đặt hạn tính từ hôm nay.'),
        h('div', { className: 'grid' },
            field('Thêm', 'months', '1', { options: [1, 2, 3, 6, 12].map((m) => [String(m), `${m} tháng`]), onchange: (e) => { amount.querySelector('input').value = priceOf(Number(e.target.value)); } }),
            amount, field('Ghi chú', 'note', '', { maxLength: 300, hint: 'Ví dụ: chuyển khoản Zalo, tặng thêm' }))], 'Gia hạn', async (data) => {
        const r = await api('POST', `/accounts/${a.id}/renew`, { months: Number(data.months), amount: data.amount === null ? undefined : Number(data.amount), note: data.note ?? '' });
        toast(`Đã gia hạn đến ${day(r.expires_at)}`);
        await refresh();
    });
    const pay = a.pay && h('section', {}, h('h3', {}, 'Gửi khách để tự chuyển khoản'),
        h('p', { className: 'muted' }, `${a.pay.bank}, số tài khoản ${a.pay.account_no}, ${a.pay.account_name}. Nội dung: `, h('code', {}, a.pay.code), '. Khách quét mã là app ngân hàng điền sẵn số tiền và nội dung.'),
        h('div', { className: 'qr-row' }, a.pay.prices.map((p) => h('figure', {}, qrImage(p.qr, `Mã VietQR gia hạn ${p.months} tháng`), h('figcaption', {}, `${p.months} tháng, ${money(p.amount)}`)))));
    const latest = (a.renewals ?? []).find((x) => !x.reverted);
    const history = table(['Lúc', 'Thêm', 'Số tiền', 'Cách', 'Đến ngày', ''], (a.renewals ?? []).map((x) => [num(time(x.at)), num(`${x.months} tháng`), num(money(x.amount)),
        h('td', {}, SOURCES[x.source], sub([x.note, x.by].filter(Boolean).join(', '))), num(day(x.expires_after)), h('td', { className: 'act' }, x.reverted ? tag('Đã hủy', 'bad') : x === latest && button('Hủy lần này', async () => {
            if (!(await ask('Hủy lần gia hạn này?', `Ngày hết hạn trở về như trước khi gia hạn, ${money(x.amount)} bị bỏ khỏi doanh thu. Dùng khi bấm nhầm.`, 'Hủy lần gia hạn', true))) return;
            await api('DELETE', `/accounts/${a.id}/renewals/${x.id}`);
            toast('Đã hủy lần gia hạn');
            await refresh();
        }, 'danger'))]), 'Chưa gia hạn lần nào.');
    return h('div', {}, renew, pay, h('h3', {}, 'Lịch sử gia hạn'), history);
}
