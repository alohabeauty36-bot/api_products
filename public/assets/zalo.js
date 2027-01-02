'use strict';
// Trang Zalo Mini App: nối Mini App với Checkout SDK, nhắn tin Zalo cho khách, đăng nhập thử trên máy. Cài đặt dùng chung với website ở Bán lẻ.

async function showZalo(main, tab) {
    const conf = await api('GET', '/store/settings');
    settings.store = conf;
    openParts.zalo = tab || openParts.zalo;
    main.replaceChildren(pageHead('Zalo Mini App', 'Kết nối và nhắn tin riêng của Zalo. Sản phẩm, đơn hàng, phí giao, ưu đãi dùng chung với website, xem ở Bán lẻ.'),
        h('div', { className: 'card' }, zaloForm(conf)), ...clean([conf.dev_machine && h('div', { className: 'card after' }, testTokenBox())]));
}

function zaloForm(c) {
    const secret = (label, name, hint) => field(label, name, '', { type: 'password', autocomplete: 'off', placeholder: c[`has_${name}`] ? 'Đã lưu, bỏ trống để giữ' : '', hint });
    const zaloResult = h('div');
    return form([
        parts('zalo', [
            ['ket-noi', 'Kết nối', [
                h('h3', {}, 'Nối Zalo'),
                h('ol', { className: 'steps' },
                    h('li', {}, 'Trong trang quản lý Mini App, mở Checkout SDK, thêm hai cách thanh toán: COD và Chuyển khoản ngân hàng (điền đúng tài khoản ở Bán lẻ, Cài đặt cửa hàng, phần Nhận tiền).'),
                    h('li', {}, 'Ô Notify URL của cả hai dán địa chỉ ', h('code', {}, c.notify_url), '.'), h('li', {}, 'Chép các khóa về đây.')),
                h('div', { className: 'grid' }, field('Mini App ID', 'app_id', c.app_id, { inputMode: 'numeric' }), secret('App Secret', 'app_secret', 'Của Zalo App, ở developers.zalo.me'), secret('Private Key', 'private_key', 'Ở cấu hình chung của Checkout SDK')),
                checkbox('Chạy thử thanh toán', 'sandbox', c.sandbox, 'Dùng COD_SANDBOX và BANK_SANDBOX, chỉ người phát triển Mini App thấy. Bán thật thì bỏ tích.')]],
            ['nhan-tin', 'Nhắn tin', [
                h('h3', {}, 'Nhắn Zalo cho khách'),
                h('p', { className: 'muted' }, 'Khách nhận tin Zalo khi đơn được xác nhận và khi hàng gửi đi, theo số điện thoại trong đơn. Có phí: Zalo OA phải ở gói Tăng trưởng hoặc Toàn diện, và mỗi tin trừ tiền trong tài khoản ZBS của bạn. Tin nào không gửi được thì lịch sử đơn ghi lý do.'),
                h('details', {}, h('summary', {}, 'Cách nối'), h('ol', { className: 'steps' },
                    h('li', {}, 'Trên developers.zalo.me, liên kết ứng dụng Zalo đang dùng cho Mini App với Zalo OA, và chép ID ứng dụng (khác Mini App ID).'),
                    h('li', {}, 'Trên trang ZBS của Zalo, nạp tiền rồi tạo mẫu tin loại Giao dịch, gửi Zalo duyệt. Mẫu tin chỉ dùng các ô: ', Object.entries(c.zalo_params).flatMap(([name, about], i) => [i ? ', ' : '', h('code', {}, name), ` (${about})`]), '.'),
                    h('li', {}, 'Trên developers.zalo.me mở API Explorer, chọn OA Access Token, bấm Lấy Access Token rồi chép ô Refresh token. Đừng dùng refresh token này ở phần mềm khác, vì mỗi cái chỉ dùng được một lần.'),
                    h('li', {}, 'Điền các ô dưới đây, lưu, rồi bấm Kiểm tra mẫu tin. Đặt thử một đơn bằng số của bạn trước khi bán thật.'))),
                checkbox('Nhắn tin cho khách', 'zalo_on', c.zalo_on, 'Bỏ tích là không gửi tin nào, không tốn phí.'),
                h('div', { className: 'grid' }, field('ID ứng dụng Zalo', 'zalo_app_id', c.zalo_app_id, { inputMode: 'numeric', pattern: '[0-9]{5,30}' }), secret('Refresh token', 'zalo_refresh_token', 'Phần mềm tự đổi về sau. Chỉ dán lại khi lịch sử đơn báo Zalo không nhận'),
                    field('Mã mẫu tin đơn đã xác nhận', 'zalo_confirmed_id', c.zalo_confirmed_id, { inputMode: 'numeric', pattern: '[0-9]{1,20}', hint: 'Bỏ trống là không nhắn ở bước này' }),
                    field('Mã mẫu tin đơn đã gửi', 'zalo_shipping_id', c.zalo_shipping_id, { inputMode: 'numeric', pattern: '[0-9]{1,20}', hint: 'Nên có ô carrier, tracking_code' })),
                c.has_zalo_refresh_token && h('div', { className: 'bar gap' }, button('Kiểm tra mẫu tin', async () => {
                    const { items } = await api('POST', '/store/zalo-messages');
                    zaloResult.replaceChildren(...items.map((t) => h('p', { className: `notice ${t.problem ? 'error' : 'ok'}` }, `${t.event === 'confirmed' ? 'Đơn đã xác nhận' : 'Đơn đã gửi'}: ${t.problem || `mẫu "${t.name}" dùng được${t.price ? `, giá ${t.price}đ mỗi tin` : ''}.`}`)));
                })), zaloResult]],
        ], (key) => setTab('zalo', key))], 'Lưu cài đặt Zalo', async (data) => {
        await api('PUT', '/store/settings', data);
        delete document.querySelector('main form').dataset.dirty;
        toast('Đã lưu cài đặt Zalo');
        await open('zalo', openParts.zalo);
    });
}

/** Chỉ hiện khi trang quản trị mở ngay trên máy chạy máy chủ. */
function testTokenBox() {
    const out = h('div');
    return h('div', {}, h('h3', {}, 'Đăng nhập thử trên máy'),
        h('p', { className: 'muted' }, 'Tạo access token thử để xem tab Đơn hàng, tab Điểm và đặt hàng khi chưa nối Zalo. Dán token vào cửa sổ chay-local.bat của Mini App. Token chỉ dùng được trên máy này, máy chủ trên hosting không nhận.'),
        button('Tạo access token thử', async () => {
            const { access_token: value } = await api('POST', '/store/test-token');
            const box = field('Access token thử', '', value, { readOnly: true, hint: 'Chỉ hiện một lần. Mỗi token là một khách mới, token tạo trước đó hết dùng được.' });
            const input = box.querySelector('input');
            out.replaceChildren(box, button('Chép token', async () => {
                input.select();
                try { await navigator.clipboard.writeText(value); } catch { document.execCommand('copy'); }
                toast('Đã chép access token thử');
            }));
        }), out);
}
