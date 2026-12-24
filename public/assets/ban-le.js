'use strict';
// Bán lẻ trên Zalo Mini App: đơn hàng nhân viên xác nhận, cài đặt cửa hàng; tab Bán lẻ trong cửa sổ sản phẩm.

const storeFilter = { q: '', status: 'new' };
const ORDER_STATES = { new: ['Chờ xác nhận', 'warn'], confirmed: ['Đã xác nhận', ''], shipping: ['Đang giao', ''], done: ['Đã giao', 'ok'], canceled: ['Đã hủy', 'bad'] };
const ORDER_NEXT = { new: ['confirmed', 'Xác nhận đơn'], confirmed: ['shipping', 'Đã gửi hàng'], shipping: ['done', 'Đã giao xong'] };
const METHODS = { cod: 'Trả khi nhận hàng', bank: 'Chuyển khoản' };
const PAID = { unpaid: ['Chưa thu tiền', 'warn'], paid: ['Đã thu tiền', 'ok'], refunded: ['Đã hoàn tiền', ''] };

async function showStore(main, tab) {
    const conf = await api('GET', '/store/settings');
    const orders = await listBox({ path: '/store/orders', filter: storeFilter, search: 'Tìm mã đơn, ví dụ DH12', nested: true,
        states: [['new', 'Chờ xác nhận', 'new'], ['confirmed', 'Đã xác nhận', 'confirmed'], ['shipping', 'Đang giao', 'shipping'], ['done', 'Đã giao', 'done'], ['canceled', 'Đã hủy', 'canceled'], ['', 'Tất cả', 'total']],
        heads: ['Đơn', 'Người nhận', 'Tổng tiền', 'Thanh toán', 'Trạng thái'], empty: 'Chưa có đơn nào.',
        row: (o, again) => ({ open: () => orderDialog(o, again), cells: [h('td', {}, link(o.code, () => orderDialog(o, again)), sub(time(o.created_at))),
            h('td', {}, o.receiver.name, sub(o.receiver.phone)), num(money(o.total)), h('td', {}, METHODS[o.method], ' ', tag(...PAID[o.payment])), tag(...ORDER_STATES[o.status])] }) });
    const list = h('div', {}, orders.nodes);
    const setup = storeSettingsForm(conf, () => open('store', 'cai-dat'));
    const view = tabs([{ key: 'don-hang', label: 'Đơn hàng', panel: list }, { key: 'cai-dat', label: conf.enabled ? 'Cài đặt cửa hàng' : 'Cài đặt cửa hàng (chưa mở)', panel: setup }], tab, (key) => setTab('store', key));
    main.replaceChildren(pageHead('Bán lẻ', 'Đơn của người mua trên Zalo Mini App. Danh sách tự cập nhật 30 giây một lần.'), view.bar, list, setup);
    clearInterval(logTimer);
    logTimer = setInterval(() => orders.load().catch(() => { /* mất mạng: lần sau thử lại */ }), 30000);
}

function orderDialog(o, reload) {
    const dlg = dialog(`Đơn ${o.code}`, { note: `Đặt lúc ${time(o.created_at)}` });
    const save = async (change) => {
        const r = await api('PATCH', `/store/orders/${o.id}`, change);
        dlg.close();
        toast(r.warning || 'Đã lưu đơn', Boolean(r.warning));
        await reload();
        orderDialog(r, reload);
    };
    const next = ORDER_NEXT[o.status];
    const alive = o.status !== 'canceled';
    dlg.body.append(h('div', {}, h('p', {}, tag(...ORDER_STATES[o.status]), ' ', tag(...PAID[o.payment]), ` ${METHODS[o.method]}`),
        !o.zalo_done && o.payment === 'unpaid' && alive && h('p', { className: 'notice' }, 'Zalo chưa báo khách xong bước thanh toán. Gọi khách hỏi lại trước khi xác nhận.'),
        o.method === 'bank' && o.payment === 'unpaid' && alive && h('p', { className: 'notice' }, `Mở app ngân hàng, tìm khoản ${money(o.total)} có nội dung ${o.code}. Thấy tiền rồi mới bấm Đã nhận tiền.`),
        h('h3', {}, 'Người nhận'), h('p', {}, `${o.receiver.name}, `, h('a', { href: `tel:${o.receiver.phone}` }, o.receiver.phone), sub(o.receiver.address), o.note && sub(`Ghi chú: ${o.note}`)),
        table(['Sản phẩm', 'Giá', 'Số lượng', 'Thành tiền'], [...o.items.map((i) => [i.name, num(money(i.price)), num(i.quantity), num(money(i.price * i.quantity))]),
            ['Phí giao hàng', '', '', num(money(o.shipping_fee))], [h('b', {}, 'Tổng cộng'), '', '', num(h('b', {}, money(o.total)))]], ''),
        h('div', { className: 'foot' }, h('div', { className: 'bar' },
            alive && o.status !== 'done' && button('Hủy đơn', async () => {
                if (await ask(`Hủy đơn ${o.code}?`, `Hàng được trả về tồn kho và không mở lại đơn được.${o.payment === 'paid' ? ' Đơn đã thu tiền: hủy xong nhớ chuyển trả khách rồi bấm Đã hoàn tiền.' : ''}`, 'Hủy đơn', true)) await save({ status: 'canceled' });
            }, 'danger'),
            o.payment === 'paid' && button('Đã hoàn tiền', async () => {
                if (await ask('Đã trả tiền cho khách?', `Chỉ bấm sau khi đã chuyển trả ${money(o.total)}. Trang này không tự chuyển tiền.`, 'Đã hoàn tiền', true)) await save({ payment: 'refunded' });
            }),
            o.payment === 'unpaid' && alive && button('Đã nhận tiền', async () => {
                if (await ask(`Đã nhận đủ ${money(o.total)}?`, 'Khách sẽ thấy đơn đã thanh toán. Bấm nhầm thì không đổi lại thành chưa thu được.', 'Đã nhận tiền')) await save({ payment: 'paid' });
            }),
            next && button(next[1], () => save({ status: next[0] }), 'primary')))));
}

function storeSettingsForm(c, reload) {
    const secret = (label, name, hint) => field(label, name, '', { type: 'password', autocomplete: 'off', placeholder: c[`has_${name}`] ? 'Đã lưu, bỏ trống để giữ' : '', hint });
    const box = form([
        checkbox('Mở cửa hàng', 'enabled', c.enabled, 'Tắt thì người mua không xem và đặt hàng được, đơn cũ vẫn xem được.'),
        h('div', { className: 'grid' }, field('Tên cửa hàng', 'name', c.name, { maxLength: 100 }), field('Số điện thoại', 'phone', c.phone, { inputMode: 'tel', hint: 'Người mua bấm để gọi' }),
            field('Phí giao hàng (đồng)', 'shipping_fee', c.shipping_fee, { type: 'number', min: 0, step: 1000, hint: 'Một mức cho mọi đơn' })),
        h('h3', {}, 'Tài khoản nhận chuyển khoản'),
        h('p', { className: 'muted' }, 'Riêng cho bán lẻ, khác tài khoản thu tiền gia hạn ở mục Doanh thu. Nhân viên tự kiểm tra tiền về rồi bấm Đã nhận tiền trong đơn.'),
        h('div', { className: 'grid' }, field('Ngân hàng', 'bank_bin', c.bank_bin, { options: [['', 'Chọn ngân hàng'], ...Object.entries(c.banks)] }),
            field('Số tài khoản', 'account_no', c.account_no, { inputMode: 'numeric', pattern: '[0-9]{4,20}' }), field('Tên chủ tài khoản', 'account_name', c.account_name, { maxLength: 60, hint: 'Viết không dấu như trên thẻ' })),
        h('h3', {}, 'Nối Zalo'),
        h('ol', { className: 'steps' },
            h('li', {}, 'Trong trang quản lý Mini App, mở Checkout SDK, thêm hai cách thanh toán: COD và Chuyển khoản ngân hàng (điền đúng tài khoản ở trên).'),
            h('li', {}, 'Ô Notify URL của cả hai dán địa chỉ ', h('code', {}, c.notify_url), '.'), h('li', {}, 'Chép các khóa về đây.')),
        h('div', { className: 'grid' }, field('Mini App ID', 'app_id', c.app_id, { inputMode: 'numeric' }), secret('App Secret', 'app_secret', 'Của Zalo App, ở developers.zalo.me'), secret('Private Key', 'private_key', 'Ở cấu hình chung của Checkout SDK')),
        checkbox('Chạy thử thanh toán', 'sandbox', c.sandbox, 'Dùng COD_SANDBOX và BANK_SANDBOX, chỉ người phát triển Mini App thấy. Bán thật thì bỏ tích.')], 'Lưu cài đặt cửa hàng', async (data) => {
        await api('PUT', '/store/settings', data);
        delete box.dataset.dirty;
        toast('Đã lưu cài đặt cửa hàng');
        await reload();
    });
    return box;
}

/** Tab Bán lẻ trong cửa sổ sản phẩm. */
const retailForm = (p, refresh) => form([h('p', { className: 'muted' }, 'Giá và tồn kho trên Zalo Mini App, tách khỏi giá gợi ý đăng Shopee ở tab Cơ bản. Mini App dùng tên và mô tả của bộ 1 trong đợt đang dùng.'),
    h('div', { className: 'grid' }, field('Giá bán lẻ (đồng)', 'price', p.retail?.price, { type: 'number', min: 1000, hint: 'Bỏ trống là không bán lẻ' }),
        field('Tồn kho', 'stock', p.retail?.stock, { type: 'number', min: 0, hint: 'Tự trừ khi có đơn, tự cộng khi hủy đơn' }))], 'Lưu giá bán lẻ', async (data) => {
    await api('PUT', `/products/${p.id}/retail`, { price: data.price && Number(data.price), stock: data.stock && Number(data.stock) });
    toast(data.price ? 'Đã lưu giá bán lẻ' : 'Đã thôi bán lẻ sản phẩm này');
    await refresh();
});
