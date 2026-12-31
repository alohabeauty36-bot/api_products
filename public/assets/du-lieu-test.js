'use strict';
// Hệ thống, tab Xóa dữ liệu test: chọn từng người đặt thử rồi xóa hẳn đơn và mọi thứ sinh ra từ đơn.

/** toBackup: mở tab Sao lưu. load gọi mỗi lần mở tab, để có đơn mới và bản sao lưu vừa tải. */
function testDataBox(toBackup) {
    const picked = new Map();       // mã khách => dòng đã chọn, giữ khi tìm và khi sang trang
    const filter = { q: '', status: '' };
    let items = [];
    let info = {};
    let list;
    const body = h('div');
    const count = () => [...picked.values()].reduce((n, b) => n + b.orders, 0);
    const bar = h('div', { className: 'bar picked', hidden: true });
    const every = h('input', { type: 'checkbox', ariaLabel: 'Chọn mọi người trong trang này', onchange: () => {
        items.forEach((b) => (every.checked ? picked.set(b.buyer, b) : picked.delete(b.buyer)));
        body.querySelectorAll('td.pick input').forEach((el) => { el.checked = every.checked; });
        paint();
    } });
    const paint = () => {
        const here = items.filter((b) => picked.has(b.buyer)).length;
        every.checked = items.length > 0 && here === items.length;
        every.indeterminate = here > 0 && !every.checked;
        bar.hidden = !picked.size;
        bar.replaceChildren(h('b', {}, `Đang chọn ${picked.size} người, ${count()} đơn`), button('Bỏ chọn', () => { picked.clear(); return list.load(); }),
            button(`Xóa ${count()} đơn test`, () => confirmDelete(), 'primary danger'));
    };
    const row = (b) => {
        const input = h('input', { type: 'checkbox', checked: picked.has(b.buyer), ariaLabel: `Chọn ${b.name}, đơn ${b.last_code}`, onchange: () => { input.checked ? picked.set(b.buyer, b) : picked.delete(b.buyer); paint(); } });
        return [h('td', { className: 'pick' }, h('label', {}, input)), h('td', {}, b.name, sub(b.phone)), num(b.orders), num(money(b.paid)), h('td', {}, b.last_code, sub(time(b.last_at))),
            b.bank ? tag(`${b.bank} đơn có tiền về ngân hàng`, 'warn') : ''];
    };

    function confirmDelete() {
        if (picked.size > info.max) throw new Error(`Mỗi lần xóa tối đa ${info.max} người. Bỏ bớt rồi xóa làm nhiều lần.`);
        const people = [...picked.values()];
        const bank = people.reduce((n, b) => n + b.bank, 0);
        const dlg = dialog(`Xóa hẳn ${count()} đơn của ${people.length} người?`, { note: 'Không hoàn tác được trên trang này. Muốn lấy lại thì phải khôi phục cả bản sao lưu.' });
        if (!info.backup_ready) {
            dlg.body.append(h('p', { className: 'notice' }, 'Tải một bản sao lưu trước, để chọn nhầm khách thật còn lấy lại được. Những người đang chọn vẫn được giữ.'), h('div', { className: 'bar' }, button('Mở tab Sao lưu', () => { dlg.close(); toBackup(); }, 'primary')));
            return;
        }
        const box = form(clean([bank > 0 && h('p', { className: 'notice error' }, `${bank} đơn có tiền chuyển khoản thật về ngân hàng. Chắc chắn đó là tiền bạn tự chuyển thử thì mới xóa.`),
            h('ul', { className: 'steps' }, people.slice(0, 10).map((b) => h('li', {}, `${b.name}${b.phone ? `, ${b.phone}` : ''}: ${b.orders} đơn`)), people.length > 10 && h('li', {}, `và ${people.length - 10} người khác`)),
            checkbox('Cộng hàng của các đơn này về tồn kho', 'restock', true, 'Bỏ tích nếu bạn đã tự sửa lại tồn kho sau khi đặt thử. Đơn đã hủy không cộng lần nữa'),
            field('Mật khẩu đăng nhập trang này', 'password', '', { type: 'password', required: true, autocomplete: 'current-password', hint: 'Để chắc người xóa là bạn' }), settings.two_step && otpField()]), `Xóa ${count()} đơn test`, async (data) => {
            let r;
            try {
                r = await api('POST', '/test-data/delete', { ...data, buyers: [...picked.keys()], orders: count() });
            } catch (err) {
                if (err.code !== 'ORDERS_CHANGED') throw err;
                picked.clear();
                dlg.close();
                toast(err.message, true);
                await list.load();
                return;
            }
            picked.clear();
            dlg.close();
            watchOrders.check();
            const also = [r.reviews && `${r.reviews} đánh giá`, r.payments && `${r.payments} khoản chuyển khoản`].filter(Boolean).join(', ');
            toast(`Đã xóa ${r.orders} đơn test${also ? `, ${also}` : ''}.`);
            if (r.missed.length) dialog('Cần tự cộng tồn kho', { note: 'Các phân loại này đã đổi sau khi đặt thử nên phần mềm chưa cộng kho. Mở Bán lẻ, tab Sản phẩm để sửa.' }).body.append(h('ul', { className: 'steps' }, r.missed.map((m) => h('li', {}, m))));
            await list.load();
        });
        box.querySelector('.foot button.primary').classList.add('danger');
        box.addEventListener('input', () => { delete box.dataset.dirty; });      // không có gì để lưu nên không báo "chưa lưu"
        dlg.body.append(box);
    }

    const box = h('div', {}, h('p', {}, 'Chọn những người đã đặt thử trên Mini App rồi xóa. Mọi đơn của người đó mất hẳn, kèm điểm, mã giảm giá đã tặng, lượt quay, đánh giá, khoản chuyển khoản, và không còn tính vào doanh thu.'),
        h('p', { className: 'muted' }, 'Giữ nguyên: sản phẩm, danh mục, bài viết, banner, mã giảm giá của cửa hàng, cài đặt, tài khoản khách của app Windows. Khách thật muốn xóa thông tin thì dùng Bán lẻ, tab Khách hàng, vì đơn đã bán phải giữ cho kế toán.'), body);
    const load = async () => {
        try {
            if (list) { await list.load(); return; }
            list = await listBox({ path: '/test-data', filter, search: 'Tìm mã đơn, 4 số cuối hoặc số điện thoại', nested: true, tools: bar,
                states: [['', 'Tất cả người đặt', 'total'], ['bank', 'Có tiền về ngân hàng', 'bank']], heads: [h('label', { className: 'pick-all', title: 'Chọn mọi người trong trang này' }, every), 'Người đặt', 'Số đơn', 'Đã thu', 'Đơn gần nhất', ''],
                empty: 'Chưa có đơn nào nên không có gì để xóa.', row,
                loaded: (rows, again, data) => {
                    items = rows;
                    info = data;
                    rows.forEach((b) => { if (picked.has(b.buyer)) picked.set(b.buyer, b); });      // số đơn mới nhất
                    paint();
                } });
            body.replaceChildren(...list.nodes);
        } catch (err) {
            toast(err.message, true);
        }
    };
    return { box, load };
}
