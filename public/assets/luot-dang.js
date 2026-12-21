'use strict';
// Lượt đăng app báo lại: tổng hợp sản phẩm, khách, khách không đăng gì; danh sách từng lượt; tab trong cửa sổ khách.

const postFilter = { q: '', status: '', days: '30' };
const POST_STATES = { posted: ['Đã đăng', 'ok'], exists: ['Shop có sẵn', ''], failed: ['Lỗi', 'bad'] };
const postState = (s) => tag(...(POST_STATES[s] ?? [s]));

function postRow(r, withUser = true) {
    return [num(time(r.at)), withUser && h('td', {}, link(r.username || `#${r.account_id}`, () => accountDialog(r.account_id, async () => {}, 'luot-dang'))),
        h('td', { className: 'wide' }, r.name || r.product_id || 'Không rõ tên', sub([r.product_id && `Kho: ${r.product_id}`, r.shop && `Shop ${r.shop}`].filter(Boolean).join(', '))),
        h('td', {}, postState(r.status), sub(r.message))].filter(Boolean);
}

async function showPosts(main, tab) {
    const period = h('select', { ariaLabel: 'Khoảng thời gian', onchange: (e) => { postFilter.days = e.target.value; open('posts', view.current); } },
        [['1', '24 giờ qua'], ['7', '7 ngày qua'], ['30', '30 ngày qua'], ['90', '90 ngày qua']].map(([v, t]) => h('option', { value: v }, t)));
    period.value = postFilter.days;
    const s = await api('GET', `/posts/summary?days=${postFilter.days}`);
    const reload = () => open('posts', view.current);
    const c = s.counts;
    const fact = (n, text, cls = '') => h('div', { className: cls }, h('b', {}, n.toLocaleString('vi-VN')), text);

    const overview = h('div', {},
        h('div', { className: 'facts static' }, fact(c.posted, 'sản phẩm đã đăng'), fact(c.accounts, 'khách có đăng'), fact(c.shops, 'shop có đăng'),
            fact(c.failed, 'lượt lỗi', c.failed ? 'warn' : ''), fact(s.idle.length, 'khách còn hạn chưa đăng gì', s.idle.length ? 'warn' : '')),
        h('div', { className: 'two' },
            h('section', {}, h('h2', {}, 'Sản phẩm kho được đăng nhiều'), table(['Sản phẩm', 'Lượt', 'Khách', 'Shop'], s.products.map((p) => ({ open: () => productDialog(p.product_id, reload), cells: [
                h('td', {}, link(p.name, () => productDialog(p.product_id, reload)), sub(p.product_id)), num(p.posted), num(p.accounts), num(p.shops)] })), 'Chưa có sản phẩm kho nào được đăng.')),
            h('section', {}, h('h2', {}, 'Khách đăng nhiều'), table(['Khách', 'Lượt', 'Shop', 'Gần nhất'], s.accounts.map((a) => ({ open: () => accountDialog(a.id, reload, 'luot-dang'), cells: [
                link(a.username, () => accountDialog(a.id, reload, 'luot-dang')), num(a.posted), num(a.shops), num(time(a.last_at))] })), 'Chưa có khách nào đăng.'))));

    const idle = h('div', {}, h('p', { className: 'muted' }, 'Khách còn hạn nhưng không đăng sản phẩm nào trong khoảng thời gian đã chọn. Nên hỏi thăm trước khi họ hết hạn. Khách dùng app cũ hơn 0.21.0 chưa báo lượt đăng nên cũng nằm ở đây.'),
        table(['Khách', 'Lần đăng gần nhất', 'Dùng đến', ''], s.idle.map((a) => ({ open: () => accountDialog(a.id, reload), cells: [
            h('td', {}, link(a.username, () => accountDialog(a.id, reload)), sub(a.full_name)), num(a.last_at ? time(a.last_at) : 'Chưa đăng lần nào'), num(day(a.expires_at) || 'Không có hạn'),
            h('td', { className: 'act' }, button('Xem khách', () => accountDialog(a.id, reload)))] })), 'Mọi khách còn hạn đều có đăng.'));

    const list = h('div');
    const fillList = async () => {
        try {
            const box = await listBox({ path: '/posts', filter: postFilter, search: 'Tìm tên sản phẩm, mã kho, tên đăng nhập', nested: true,
                states: [['', 'Tất cả', 'total'], ['posted', 'Đã đăng', 'posted'], ['exists', 'Shop có sẵn', 'exists'], ['failed', 'Lỗi', 'failed']],
                heads: ['Lúc', 'Khách', 'Sản phẩm', 'Kết quả'], empty: 'Chưa có lượt đăng nào trong khoảng thời gian này.', row: (r) => postRow(r) });
            list.replaceChildren(...box.nodes);
        } catch (err) { list.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };

    const view = tabs([{ key: 'tong-hop', label: 'Tổng hợp', panel: overview }, { key: 'khong-dang', label: 'Khách không đăng', count: s.idle.length, panel: idle },
        { key: 'tung-luot', label: 'Từng lượt', panel: list, load: fillList }], tab, (key) => setTab('posts', key));
    main.replaceChildren(pageHead('Lượt đăng', 'App từ bản 0.21.0 báo lại từng lượt đăng. Không gửi ảnh hay mô tả, chỉ tên sản phẩm, mã shop và kết quả.', period), view.bar, overview, idle, list);
}

/** Tab Shop trong cửa sổ khách. */
function accountShops(a, refresh) {
    const max = a.limits.max_shops;
    return h('div', {}, h('p', { className: 'muted' }, max === null ? 'Gói không giới hạn số shop.'
        : `Đăng được trên ${max} shop dùng trước. Khách đổi shop thì xóa shop cũ ở đây để shop mới đăng được.`),
    table(['Shop', 'Máy', 'Đã đăng', 'Dùng gần nhất', 'Trạng thái', ''], a.shops.map((s) => [
        h('td', {}, s.name || 'Chưa đặt tên', sub(`Mã Shopee ${s.key}`)), h('td', {}, h('code', {}, s.device || '-')), num(s.posted), num(time(s.last_seen)),
        s.allowed ? tag('Được đăng', 'ok') : tag('Vượt gói', 'bad'),
        h('td', { className: 'act' }, button('Xóa shop', async () => {
            if (!(await ask(`Xóa shop ${s.name || s.key}?`, 'Khách dùng lại shop này thì app khai lại, tính như shop mới. Lượt đăng cũ vẫn còn trong thống kê.', 'Xóa shop', true))) return;
            await api('DELETE', `/accounts/${a.id}/shops/${s.id}`);
            toast('Đã xóa shop');
            await refresh();
        }, 'danger'))]), 'Khách chưa đăng trên shop nào, hoặc đang dùng app cũ hơn 0.21.0.'));
}

/** Tab Lượt đăng trong cửa sổ khách. */
function accountPosts(id) {
    const box = h('div');
    const load = async () => {
        try {
            const d = await api('GET', `/posts?account=${id}&days=30`);
            box.replaceChildren(h('p', { className: 'muted' }, d.total ? `30 ngày qua: ${d.counts.posted} sản phẩm đã đăng, ${d.counts.exists} lượt shop có sẵn, ${d.counts.failed} lượt lỗi. Dưới đây là ${d.items.length} lượt gần nhất.`
                : 'Khách chưa báo lượt đăng nào trong 30 ngày.'), ...(d.total ? [table(['Lúc', 'Sản phẩm', 'Kết quả'], d.items.map((r) => postRow(r, false)), '')] : []));
        } catch (err) { box.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };
    return { box, load };
}

/** Tab Lượt đăng trong cửa sổ sản phẩm: khách nào đăng sản phẩm này lên shop nào. */
function productPosts(id) {
    const box = h('div');
    const load = async () => {
        try {
            const d = await api('GET', `/posts?${new URLSearchParams({ product: id, days: 30 })}`);
            box.replaceChildren(h('p', { className: 'muted' }, d.total ? `30 ngày qua: ${d.counts.posted} lượt đã đăng, ${d.counts.exists} lượt shop có sẵn, ${d.counts.failed} lượt lỗi. Dưới đây là ${d.items.length} lượt gần nhất.`
                : 'Chưa khách nào báo đăng sản phẩm này trong 30 ngày.'), ...(d.total ? [table(['Lúc', 'Khách', 'Tên đã đăng', 'Kết quả'], d.items.map((r) => postRow(r)), '')] : []));
        } catch (err) { box.replaceChildren(h('p', { className: 'notice error' }, err.message)); }
    };
    return { box, load };
}
