'use strict';
// Bán lẻ: cửa sổ đơn hàng, phiếu giao để in, doanh thu bán lẻ, báo đơn mới ở menu.

const ORDER_STATES = { new: ['Chờ xác nhận', 'warn'], confirmed: ['Đã xác nhận', ''], shipping: ['Đang giao', ''], done: ['Đã giao', 'ok'], canceled: ['Đã hủy', 'bad'] };
const ORDER_NEXT = { new: ['confirmed', 'Xác nhận đơn'], confirmed: ['shipping', 'Gửi hàng'], shipping: ['done', 'Đã giao xong'] };
const ORDER_SOURCES = { zalo: ['Zalo', 'zalo'], web: ['Web', 'web'] };
const BUYER_KINDS = { zalo: 'Tài khoản Zalo', web: 'Tài khoản web (Google)', linked: 'Đã nối tài khoản web với Zalo', guest: 'Mua trên web, không tài khoản' };
const METHODS = { cod: 'Trả khi nhận hàng', bank: 'Chuyển khoản' };
const PAID = { unpaid: ['Chưa thu tiền', 'warn'], paid: ['Đã thu tiền', 'ok'], refunded: ['Đã hoàn tiền', ''] };
const CARRIERS = ['Giao Hàng Nhanh', 'Giao Hàng Tiết Kiệm', 'Viettel Post', 'VNPost', 'J&T Express', 'Ahamove', 'Grab', 'Tự giao'];
const CANCEL_REASONS = ['Khách đổi ý', 'Không liên lạc được khách', 'Hết hàng', 'Khách không nhận hàng', 'Đơn đặt trùng'];
const RETURN_REASONS = ['Khách không ưng', 'Hàng bị lỗi hoặc hỏng', 'Giao sai hàng', 'Khách không nhận hàng'];

// ------------------------------------------------------------------ cửa sổ đơn
async function orderDialog(id, reload, tab = 'don') {
    const o = await api('GET', `/store/orders/${id}`);
    const dlg = dialog(`Đơn ${o.code}`, { note: `Đặt lúc ${time(o.created_at)}` });
    const save = async (change, stay = 'don', over = null) => {
        if (stay === 'don' && !(await leave(dlg.body))) return;
        const r = await api('PATCH', `/store/orders/${o.id}`, change);
        over?.close();
        dlg.close();
        toast(r.warning || 'Đã lưu đơn', Boolean(r.warning));
        watchOrders.check();
        await reload();
        await orderDialog(o.id, reload, stay);
    };
    const alive = o.status !== 'canceled';
    const next = o.payment === 'refunded' ? null : ORDER_NEXT[o.status];
    const main = h('div', {}, h('p', {}, tag(...ORDER_SOURCES[o.source]), ' ', tag(...ORDER_STATES[o.status]), ' ', tag(...PAID[o.payment]), ` ${METHODS[o.method]}`),
        o.cancel_reason && h('p', { className: 'notice' }, `Lý do hủy: ${o.cancel_reason}`),
        o.payment === 'refunded' && alive && o.status !== 'done' && h('p', { className: 'notice' }, 'Đơn đã hoàn tiền. Bấm Hủy đơn để trả hàng về kho.'),
        !alive && o.payment === 'paid' && h('p', { className: 'notice' }, `Đơn đã hủy nhưng chưa trả tiền khách. Chuyển trả ${money(o.total)} rồi bấm Đã hoàn tiền.`),
        o.source === 'zalo' && !o.zalo_done && o.payment === 'unpaid' && alive && h('p', { className: 'notice' }, 'Zalo chưa báo khách xong bước thanh toán. Gọi khách hỏi lại trước khi xác nhận.'),
        o.method === 'bank' && o.payment === 'unpaid' && alive && h('p', { className: 'notice' }, `Chờ khoản ${money(o.total)} có nội dung ${o.code}. Thấy tiền trong app ngân hàng rồi mới bấm Đã nhận tiền.`),
        o.staff_note && h('p', { className: 'notice ok' }, `Ghi chú nội bộ: ${o.staff_note}`),
        h('h3', {}, 'Người nhận'), h('p', {}, o.receiver.name, o.receiver.phone && [', ', h('a', { href: `tel:${o.receiver.phone}` }, o.receiver.phone)], sub(o.receiver.address), o.erase_at && heldReceiver(o), o.zone && sub(`Khu vực: ${o.zone}`), o.note && sub(`Ghi chú của khách: ${o.note}`)),
        (o.carrier || o.tracking_code) && h('p', {}, 'Vận đơn: ', [o.carrier, o.tracking_code].filter(Boolean).join(', ')),
        table(['Sản phẩm', 'Giá', 'Số lượng', 'Thành tiền'], [...o.items.map((i) => [i.name, num(money(i.price)), num(i.quantity), num(money(i.price * i.quantity))]),
            ...(o.reward ? [[o.points_used ? `Đổi ${points(o.points_used)}: ${o.reward.name}` : o.reward.name, '', '', num(o.reward.discount ? `-${money(o.reward.discount)}` : 'Quà tặng')]] : []),
            ['Phí giao hàng', '', '', num(money(o.shipping_fee))], [h('b', {}, 'Tổng cộng'), '', '', num(h('b', {}, money(o.total)))]], ''),
        o.points > 0 && alive && !o.erase_at && o.payment !== 'refunded' && h('p', { className: 'muted' }, `Khách được ${points(o.points)} khi đơn đã giao và đã thu tiền.`),
        h('div', { className: 'foot' }, h('div', { className: 'bar' },
            !o.erase_at && button('Lịch sử mua hàng', async () => buyerDialog((await api('GET', `/store/customers?q=${o.code}`)).items[0])),
            alive && !o.erase_at && button('In phiếu giao', () => printSlips([o])),
            alive && button(o.status === 'done' ? 'Khách trả hàng' : 'Hủy đơn', () => cancelDialog(o, save), 'danger'),
            o.payment === 'paid' && button('Đã hoàn tiền', async () => {
                if (await ask('Đã trả tiền cho khách?', `Chỉ bấm sau khi đã chuyển trả ${money(o.total)}. Trang này không tự chuyển tiền.${o.status === 'done' ? ' Mã quà tặng từ đơn này mà khách chưa dùng sẽ bị thu lại. Khách gửi hàng về thì bấm thêm Khách trả hàng.' : ''}`, 'Đã hoàn tiền', true)) await save({ payment: 'refunded' });
            }),
            o.payment === 'unpaid' && alive && button('Đã nhận tiền', async () => {
                if (await ask(`Đã nhận đủ ${money(o.total)}?`, 'Khách sẽ thấy đơn đã thanh toán. Bấm nhầm thì không đổi lại thành chưa thu được.', 'Đã nhận tiền')) await save({ payment: 'paid' });
            }),
            next && button(next[1], () => (next[0] === 'shipping' ? shipDialog(o, save) : save({ status: next[0] })), 'primary'))));

    const open = ['new', 'confirmed'].includes(o.status);
    const lock = { disabled: !open };
    const edit = form(clean([!open && h('p', { className: 'muted' }, 'Đơn đã gửi đi hoặc đã hủy nên không sửa được người nhận.'),
        h('div', { className: 'grid' }, field('Tên người nhận', 'name', o.receiver.name, { required: true, maxLength: 100, ...lock }), field('Số điện thoại', 'phone', o.receiver.phone, { required: true, inputMode: 'tel', pattern: '0[0-9]{9}', ...lock })),
        field('Địa chỉ', 'address', o.receiver.address, { required: true, maxLength: 300, ...lock, hint: open && 'Phí giao của đơn giữ nguyên khi đổi địa chỉ' }),
        ...deliveryFields(o),
        field('Ghi chú nội bộ', 'staff_note', o.staff_note, { type: 'textarea', maxLength: 1000, className: 'short', hint: 'Chỉ nhân viên thấy' })]), 'Lưu thông tin', async (d) => {
        await save({ carrier: d.carrier ?? '', tracking_code: d.tracking_code ?? '', staff_note: d.staff_note ?? '', ...(open && { receiver: { name: d.name, phone: d.phone, address: d.address } }) }, 'sua');
    });
    const history = table(['Lúc', 'Người làm', 'Việc'], o.events.map((e) => [num(time(e.at)), e.by, h('td', { className: 'wide' }, e.text)]), 'Đơn cũ, đặt trước khi có lịch sử.');
    dlg.tabs([{ key: 'don', label: 'Đơn hàng', panel: main }, { key: 'sua', label: 'Sửa thông tin', panel: edit }, { key: 'lich-su', label: 'Lịch sử', panel: history }], tab);
}

/** Đơn của khách đã yêu cầu xóa: còn trong hạn giữ thì chủ xem lại được khi cần đối chiếu. */
function heldReceiver(o) {
    if (o.erased) return sub('Đã xóa hết thông tin người nhận.');
    const box = h('div', { className: 'muted' }, `Đang giữ theo luật tới ${day(o.erase_at)}, sau đó tự xóa. `);
    if (!settings.permissions) box.append(link('Xem người nhận', async () => {
        if (!(await ask('Xem người nhận?', 'Chỉ xem khi cơ quan nhà nước yêu cầu hoặc có tranh chấp về đơn này. Lần xem được ghi vào lịch sử đơn.', 'Xem'))) return;
        const r = await api('POST', `/store/orders/${o.id}/receiver`);
        box.replaceChildren(`${r.name}, ${r.phone}, ${r.address}`);
    }));
    return box;
}

const deliveryFields = (o) => [h('div', { className: 'grid' }, field('Đơn vị giao', 'carrier', o.carrier, { options: [['', 'Chưa chọn'], ...new Set([...CARRIERS, o.carrier].filter(Boolean))].map((c) => (Array.isArray(c) ? c : [c, c])) }),
    field('Mã vận đơn', 'tracking_code', o.tracking_code, { maxLength: 60, autocomplete: 'off', hint: 'Khách thấy trong đơn của mình' }))];

function shipDialog(o, save) {
    const dlg = dialog(`Gửi hàng đơn ${o.code}`, { note: 'Chưa có mã vận đơn thì bỏ trống, điền sau ở tab Sửa thông tin.' });
    dlg.body.append(form(clean([o.method === 'bank' && o.payment === 'unpaid' && h('p', { className: 'notice error' }, `Đơn chuyển khoản này chưa nhận được ${money(o.total)}. Kiểm tra tiền trước khi gửi hàng.`), ...deliveryFields(o)]), 'Đã gửi hàng', async (d) => {
        await save({ status: 'shipping', carrier: d.carrier ?? '', tracking_code: d.tracking_code ?? '' }, 'don', dlg);
    }));
}

/** Hủy đơn, hoặc nhận hàng trả lại khi đơn đã giao. */
function cancelDialog(o, save) {
    const back = o.status === 'done';
    const dlg = dialog(back ? `Khách trả hàng đơn ${o.code}` : `Hủy đơn ${o.code}`);
    const other = field('Lý do khác', 'other', '', { required: true, maxLength: 200 });
    const input = other.querySelector('input');
    const pick = (value) => { other.hidden = input.disabled = value !== 'other'; };
    pick('');
    dlg.body.append(form(clean([h('p', { className: 'notice' }, `Không mở lại đơn được. Điểm đã đổi trả lại cho khách.${o.payment === 'paid' ? ' Đơn đã thu tiền: xong bước này nhớ chuyển trả khách rồi bấm Đã hoàn tiền.' : ''}`),
        field('Lý do', 'reason', '', { required: true, options: [['', 'Chọn lý do'], ...(back ? RETURN_REASONS : CANCEL_REASONS).map((r) => [r, r]), ['other', 'Lý do khác']], onchange: (e) => pick(e.target.value), hint: 'Khách thấy lý do này trong đơn' }), other,
        checkbox('Trả hàng về tồn kho', 'restock', true, 'Bỏ tích khi hàng hỏng, mất, không bán lại được')]), back ? 'Nhận hàng trả lại' : 'Hủy đơn', async (d) => {
        await save({ status: 'canceled', reason: d.reason === 'other' ? d.other : d.reason, restock: d.restock }, 'don', dlg);
    }));
}

/** Phiếu giao: chỉ phần này hiện khi in (admin.css, @media print). Mỗi đơn một trang. */
function printSlips(orders) {
    document.querySelectorAll('.slip').forEach((el) => el.remove());
    const slips = orders.map(slipOf);
    document.body.append(...slips);
    addEventListener('afterprint', () => slips.forEach((el) => el.remove()), { once: true });
    print();
}

function slipOf(o) {
    const shop = settings.store;
    const collect = o.payment === 'unpaid' ? o.total : 0;
    return h('section', { className: 'slip' }, h('header', {}, h('div', {}, h('strong', {}, shop.name), h('div', {}, shop.phone)), h('div', {}, h('strong', {}, o.code), h('div', {}, day(o.created_at)))),
        h('h2', {}, 'Người nhận'), h('p', {}, h('b', {}, `${o.receiver.name}, ${o.receiver.phone}`), h('br'), o.receiver.address),
        (o.carrier || o.tracking_code) && h('p', {}, `Vận đơn: ${[o.carrier, o.tracking_code].filter(Boolean).join(', ')}`), o.note && h('p', {}, `Ghi chú: ${o.note}`),
        h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, 'Sản phẩm'), h('th', {}, 'SL'), h('th', {}, 'Thành tiền'))), h('tbody', {}, o.items.map((i) => h('tr', {}, h('td', {}, i.name), h('td', {}, i.quantity), h('td', {}, money(i.price * i.quantity)))),
            o.reward && h('tr', {}, h('td', {}, o.reward.discount ? o.reward.name : `Quà tặng: ${o.reward.name}`), h('td', {}, o.reward.discount ? '' : '1'), h('td', {}, o.reward.discount ? `-${money(o.reward.discount)}` : '0đ')),
            h('tr', {}, h('td', {}, 'Phí giao hàng'), h('td'), h('td', {}, money(o.shipping_fee))), h('tr', {}, h('td', {}, h('b', {}, 'Tổng cộng')), h('td'), h('td', {}, h('b', {}, money(o.total)))))),
        h('p', { className: 'collect' }, collect ? `Thu của khách: ${money(collect)}` : 'Đã thanh toán, không thu tiền'));
}

// ------------------------------------------------------------------ doanh thu bán lẻ
const localDay = (d) => d.toLocaleDateString('sv-SE');
const reportRange = { from: localDay(new Date(Date.now() - 29 * 864e5)), to: localDay(new Date()) };

/** Tải mỗi khi mở tab. */
async function showReport(box) {
    const r = await api('GET', `/store/report?${new URLSearchParams(reportRange)}`);
    const go = (from, to = new Date()) => { Object.assign(reportRange, { from: localDay(from), to: localDay(to) }); return showReport(box); };
    const now = new Date();
    const date = (name, label) => h('label', {}, h('span', {}, label), h('input', { type: 'date', value: reportRange[name], onchange: (e) => {
        if (!e.target.value) return;
        reportRange[name] = e.target.value;
        showReport(box).catch((err) => toast(err.message, true));
    } }));
    const t = r.totals;
    const fact = (value, text, cls = '') => h('div', { className: cls }, h('b', {}, value), text);
    const label = (p) => p.split('-').reverse().join('/');
    box.replaceChildren(h('div', { className: 'bar gap range' }, date('from', 'Từ ngày'), date('to', 'Đến ngày'), button('Hôm nay', () => go(now)), button('7 ngày', () => go(new Date(now - 6 * 864e5))), button('Tháng này', () => go(new Date(now.getFullYear(), now.getMonth(), 1))),
        button('Tháng trước', () => go(new Date(now.getFullYear(), now.getMonth() - 1, 1), new Date(now.getFullYear(), now.getMonth(), 0))), button('12 tháng', () => go(new Date(now.getFullYear(), now.getMonth() - 11, 1))),
        button('Tải file Excel', () => exportOrders(r), 'primary')),
    h('div', { className: 'facts static' }, fact(money(t.total), 'đã thu'), fact(money(t.goods), 'tiền hàng'), fact(money(t.shipping), 'phí giao'), fact(t.orders, 'đơn đã thu tiền'), fact(t.placed, `đơn đặt, ${t.canceled} đơn hủy`),
        fact(money(r.debt.total), `chưa thu của ${r.debt.orders} đơn đã giao`, r.debt.orders ? 'warn' : '')),
    h('p', { className: 'muted' }, 'Tính theo ngày nhận tiền, đơn đã hoàn tiền không tính. Đơn đã giao mà chưa thu tính tới hôm nay, xem ở tab Đơn hàng.'),
    h('div', { className: 'two' }, h('section', {}, h('h2', {}, r.monthly ? 'Theo tháng' : 'Theo ngày'), table([r.monthly ? 'Tháng' : 'Ngày', 'Số đơn', 'Tiền hàng', 'Phí giao', 'Tổng'], r.periods.filter((p) => r.monthly || p.orders).map((p) => [
        num(label(p.period)), num(p.orders), num(money(p.goods)), num(money(p.shipping)), num(money(p.total))]), 'Chưa thu tiền đơn nào trong khoảng này.')),
    h('section', {}, h('h2', {}, 'Bán chạy'), table(['Sản phẩm', 'Đã bán', 'Tiền hàng'], r.products.map((p) => [p.name, num(p.quantity), num(money(p.amount))]), 'Chưa bán được sản phẩm nào trong khoảng này.'))));
}

async function exportOrders(r) {
    const { items } = await api('GET', `/store/report/orders?${new URLSearchParams({ from: r.from, to: r.to })}`);
    downloadXlsx(`don-ban-le-${r.from}-${r.to}.xlsx`, [
        { name: 'Đơn hàng', widths: [10, 8, 17, 22, 13, 40, 45, 13, 12, 12, 13, 18, 14, 17, 14, 20, 20, 25, 30], rows: [['Mã đơn', 'Nguồn', 'Đặt lúc', 'Người nhận', 'Số điện thoại', 'Địa chỉ', 'Sản phẩm', 'Tiền hàng', 'Giảm giá', 'Phí giao', 'Tổng tiền', 'Cách trả', 'Thanh toán', 'Thu tiền lúc', 'Trạng thái', 'Đơn vị giao', 'Mã vận đơn', 'Lý do hủy', 'Ghi chú của khách'],
            ...items.map((o) => [o.code, ORDER_SOURCES[o.source][0], time(o.created_at), o.receiver.name, o.receiver.phone, o.receiver.address, o.items.map((i) => `${i.name} x ${i.quantity}`).join('; '), o.items.reduce((n, i) => n + i.price * i.quantity, 0), o.reward?.discount ?? 0, o.shipping_fee, o.total,
                METHODS[o.method], PAID[o.payment][0], o.paid_at ? time(o.paid_at) : '', ORDER_STATES[o.status][0], o.carrier, o.tracking_code, o.cancel_reason, o.note])] },
        { name: 'Doanh thu', widths: [14, 10, 15, 15, 15], rows: [[r.monthly ? 'Tháng' : 'Ngày', 'Số đơn', 'Tiền hàng', 'Phí giao', 'Tổng'], ...r.periods.map((p) => [p.period.split('-').reverse().join('/'), p.orders, p.goods, p.shipping, p.total])] },
        { name: 'Bán chạy', widths: [50, 12, 15], rows: [['Sản phẩm', 'Đã bán', 'Tiền hàng'], ...r.products.map((p) => [p.name, p.quantity, p.amount])] }]);
    toast(items.length ? `Đã tải ${items.length} đơn` : 'Khoảng ngày này chưa có đơn nào, file chỉ có tiêu đề');
}

// ------------------------------------------------------------------ báo đơn mới
/** Mỗi phút hỏi số đơn chờ, hiện ở menu và tên thẻ trình duyệt; có đơn mới thì báo. */
const watchOrders = {
    timer: 0, latest: null, count: 0,
    start() {
        clearInterval(this.timer);
        this.latest = null;
        this.count = 0;
        if (!can('orders')) return;
        this.timer = setInterval(() => this.check(), 60000);
        this.check();
    },
    async check() {
        if (!token || !can('orders')) return;
        const w = await quiet('/store/waiting');
        if (!w) return;
        this.count = w.new;
        this.paint();
        if (this.latest !== null && w.latest > this.latest) toast(`Có đơn mới ${w.latest_code}. Mở Bán lẻ, tab Đơn hàng để xác nhận.`);
        this.latest = w.latest;
    },
    paint() {
        const a = document.querySelector('aside nav a[data-page=store]');
        if (!a) return;
        a.querySelector('b')?.remove();
        if (this.count) a.append(h('b', { title: 'Đơn chờ xác nhận' }, this.count));
        document.title = `${this.count ? `(${this.count}) ` : ''}${document.title.replace(/^\(\d+\) /, '')}`;
    },
};
