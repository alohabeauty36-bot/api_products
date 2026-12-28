'use strict';
// Bán lẻ trên Zalo Mini App: đơn hàng nhân viên xác nhận, sản phẩm đang bán, danh mục, khách hàng, quà đổi điểm, banner, cài đặt cửa hàng; tab Bán lẻ trong cửa sổ sản phẩm.

const storeFilter = { q: '', status: 'new' };
const retailFilter = { q: '', status: '' };
const RETAIL_STATES = { selling: ['Đang bán', 'ok'], out: ['Hết hàng', 'warn'], blocked: ['Khách chưa thấy', 'bad'], none: ['Không bán', ''] };
const ORDER_STATES = { new: ['Chờ xác nhận', 'warn'], confirmed: ['Đã xác nhận', ''], shipping: ['Đang giao', ''], done: ['Đã giao', 'ok'], canceled: ['Đã hủy', 'bad'] };
const ORDER_NEXT = { new: ['confirmed', 'Xác nhận đơn'], confirmed: ['shipping', 'Đã gửi hàng'], shipping: ['done', 'Đã giao xong'] };
const METHODS = { cod: 'Trả khi nhận hàng', bank: 'Chuyển khoản' };
const PAID = { unpaid: ['Chưa thu tiền', 'warn'], paid: ['Đã thu tiền', 'ok'], refunded: ['Đã hoàn tiền', ''] };
const BANNER_LINKS = { none: 'Không mở gì', product: 'Một sản phẩm', line: 'Một danh mục', points: 'Màn hình Điểm' };
const points = (n) => `${n.toLocaleString('vi-VN')} điểm`;

/** Danh sách đơn: mọi đơn ở trang Bán lẻ, hoặc đơn của một khách khi filter có buyer. */
const orderList = (filter) => listBox({ path: '/store/orders', filter, search: 'Tìm mã đơn, ví dụ DH12', nested: true,
    states: [['new', 'Chờ xác nhận', 'new'], ['confirmed', 'Đã xác nhận', 'confirmed'], ['shipping', 'Đang giao', 'shipping'], ['done', 'Đã giao', 'done'], ['canceled', 'Đã hủy', 'canceled'], ['', 'Tất cả', 'total']],
    heads: ['Đơn', 'Người nhận', 'Tổng tiền', 'Thanh toán', 'Trạng thái'], empty: 'Chưa có đơn nào.',
    row: (o, again) => ({ open: () => orderDialog(o, again), cells: [h('td', {}, link(o.code, () => orderDialog(o, again)), sub(time(o.created_at))),
        h('td', {}, o.receiver.name, sub(o.receiver.phone)), num(money(o.total)), h('td', {}, METHODS[o.method], ' ', tag(...PAID[o.payment])), tag(...ORDER_STATES[o.status])] }) });

async function showStore(main, tab) {
    const [conf, orders, goods, buyers, rewards] = await Promise.all([api('GET', '/store/settings'), orderList(storeFilter), retailList(), buyerList(), api('GET', '/store/rewards')]);
    const list = h('div', {}, orders.nodes);
    const items = h('div', {}, !conf.enabled && h('div', { className: 'notice act' }, 'Cửa hàng chưa mở nên Mini App báo "Cửa hàng đang tạm nghỉ" và chưa hiện sản phẩm nào.', button('Mở Cài đặt cửa hàng', () => view.show('cai-dat'))),
        h('div', { className: 'head' }, h('p', { className: 'muted' }, 'Bấm vào sản phẩm để đặt giá và tồn kho. Sản phẩm có giá, còn hàng thì hiện trên Mini App ngay.'),
            button('Thêm sản phẩm', () => productDialog(null, goods.load), 'primary')), goods.nodes);
    const people = h('div', {}, buyers.nodes);
    const gifts = rewardList(rewards.items, conf.point_spend);
    const banners = h('div');
    const groups = h('div');
    // Tải lại mỗi lần mở tab: xếp sản phẩm, sửa danh mục ở tab này làm đổi số liệu ở tab kia
    const refresh = (key) => {
        if (key === 'san-pham') goods.load().catch((err) => toast(err.message, true));
        const [box, show] = { 'danh-muc': [groups, showCategories], banner: [banners, showBanners] }[key] ?? [];
        show?.(box).catch((err) => box.replaceChildren(h('p', { className: 'notice error' }, err.message)));
    };
    const setup = h('div', {}, storeSettingsForm(conf, () => open('store', 'cai-dat')), clean([conf.dev_machine && testTokenBox()]));
    const view = tabs([{ key: 'don-hang', label: 'Đơn hàng', panel: list }, { key: 'san-pham', label: 'Sản phẩm', panel: items }, { key: 'danh-muc', label: 'Danh mục', panel: groups }, { key: 'khach-hang', label: 'Khách hàng', panel: people },
        { key: 'doi-diem', label: 'Quà đổi điểm', panel: gifts },
        { key: 'banner', label: 'Banner', panel: banners }, { key: 'cai-dat', label: conf.enabled ? 'Cài đặt cửa hàng' : 'Cài đặt cửa hàng (chưa mở)', panel: setup }], tab, (key) => { setTab('store', key); refresh(key); });
    if (view.current !== 'san-pham') refresh(view.current);
    main.replaceChildren(pageHead('Bán lẻ', 'Sản phẩm và đơn hàng trên Zalo Mini App. Danh sách đơn tự cập nhật 30 giây một lần.'), view.bar, list, items, groups, people, gifts, banners, setup);
    clearInterval(logTimer);
    logTimer = setInterval(() => orders.load().catch(() => { /* mất mạng: lần sau thử lại */ }), 30000);
}

/** Mọi sản phẩm trong kho, đặt giá bán lẻ tại chỗ. Tên, mô tả, ảnh sửa ở cửa sổ sản phẩm của Kho hàng. */
const retailList = () => listBox({ path: '/store/products', filter: retailFilter, search: 'Tìm tên, mã sản phẩm, SKU', nested: true,
    states: [['', 'Tất cả', 'total'], ['selling', 'Đang bán', 'selling'], ['out', 'Hết hàng', 'out'], ['blocked', 'Khách chưa thấy', 'blocked'], ['none', 'Không bán', 'none']],
    heads: ['Sản phẩm', 'Danh mục', 'Giá bán lẻ', 'Tồn kho', 'Trạng thái'], empty: 'Kho chưa có sản phẩm nào. Bấm Thêm sản phẩm để tạo.',
    row: (p, reload) => ({ open: () => retailDialog(p, reload), cells: [h('td', {}, link(p.name || p.id, () => retailDialog(p, reload)), p.name && sub(p.id)),
        p.category || (p.retail && h('span', { className: 'muted' }, 'Chưa xếp')) || '', num(p.retail ? money(p.retail.price) : ''), num(p.retail?.stock ?? ''), h('td', {}, tag(...RETAIL_STATES[p.state]), p.state === 'blocked' && sub(p.problem))] }) });

async function retailDialog(p, reload) {
    const { items: categories } = await api('GET', '/store/categories');
    const dlg = dialog(p.name || p.id, { note: `Mã ${p.id}` });
    dlg.body.append(...clean([p.problem && h('p', { className: 'notice' }, `Khách chưa thấy sản phẩm này. ${p.problem}`), retailForm(p, categories, async () => { dlg.close(); await reload(); },
        [button('Sửa tên, mô tả, ảnh', async () => { dlg.close(); await productDialog(p.id, reload, 'noi-dung'); })])]));
}

const buyerList = () => listBox({ path: '/store/customers', filter: { q: '' }, search: 'Tìm khách bằng mã đơn, ví dụ DH12', nested: true, states: [['', 'Tất cả', 'total']],
    heads: ['Khách', 'Số đơn', 'Đã mua', 'Điểm còn lại', 'Mua gần nhất'], empty: 'Chưa có khách nào mua hàng.',
    row: (c) => ({ open: () => buyerDialog(c), cells: [h('td', {}, link(c.name, () => buyerDialog(c)), sub(c.phone)), num(c.orders), num(money(c.spent)), num(points(c.points)), time(c.last_at)] }) });

async function buyerDialog(c) {
    const orders = await orderList({ q: '', status: '', buyer: c.buyer });
    dialog(c.name, { note: `${c.phone}, đã mua ${money(c.spent)}, còn ${points(c.points)}` }).body.append(h('div', {}, orders.nodes));
}

function rewardList(items, spend) {
    const box = h('div');
    const draw = (list) => box.replaceChildren(
        h('div', { className: 'head' }, h('p', { className: 'muted' }, spend ? `Khách được 1 điểm cho mỗi ${money(spend)} tiền hàng, cộng khi đơn đã giao và đã thu tiền. Đổi mức này ở tab Cài đặt cửa hàng. Mỗi đơn đổi được một món.`
            : 'Chưa bật tích điểm. Điền ô Số tiền được 1 điểm ở tab Cài đặt cửa hàng.'),
            button('Thêm quà hoặc voucher', () => rewardDialog({}, draw), 'primary')),
        table(['Tên', 'Số điểm', 'Loại', 'Còn lại'], list.map((r) => ({ open: () => rewardDialog(r, draw), cells: [link(r.name, () => rewardDialog(r, draw)), num(points(r.points)),
            r.discount ? `Giảm ${money(r.discount)}` : 'Quà tặng', num(r.stock ?? 'Không giới hạn')] })), 'Chưa có quà hay voucher nào để khách đổi.'));
    draw(items);
    return box;
}

function rewardDialog(r, draw) {
    const dlg = dialog(r.id ? r.name : 'Thêm quà hoặc voucher');
    const done = (res, text) => { dlg.close(); draw(res.items); toast(text); };
    const box = form([h('div', { className: 'grid' }, field('Tên', 'name', r.name, { required: true, maxLength: 100, hint: 'Khách thấy tên này' }),
        field('Số điểm để đổi', 'points', r.points, { type: 'number', required: true, min: 1 }),
        field('Số tiền giảm (đồng)', 'discount', r.discount || '', { type: 'number', min: 1000, hint: 'Bỏ trống nếu là quà tặng kèm đơn' }),
        field('Số lượng còn', 'stock', r.stock, { type: 'number', min: 0, hint: 'Bỏ trống là không giới hạn. Tự trừ khi khách đổi' }))], 'Lưu', async (data) => {
        const res = await api(r.id ? 'PUT' : 'POST', `/store/rewards${r.id ? `/${r.id}` : ''}`, data);
        delete box.dataset.dirty;
        done(res, 'Đã lưu');
    }, r.id ? [button('Xóa', async () => {
        if (await ask(`Xóa ${r.name}?`, 'Khách không đổi được món này nữa. Đơn đã đổi giữ nguyên.', 'Xóa', true)) done(await api('DELETE', `/store/rewards/${r.id}`), 'Đã xóa');
    }, 'danger')] : []);
    dlg.body.append(box);
}

/** Danh mục sản phẩm: thanh chọn loại hàng ở trang chủ Mini App. Tải mỗi khi mở tab. */
async function showCategories(box) {
    const draw = (list) => box.replaceChildren(
        h('div', { className: 'head' }, h('p', { className: 'muted' }, 'Thanh chọn loại hàng ở trang chủ Mini App, đứng sau mục Tất cả. Muốn xếp sản phẩm vào danh mục thì mở sản phẩm ở tab Sản phẩm.'),
            button('Thêm danh mục', () => categoryDialog({ position: list.reduce((top, c) => Math.max(top, c.position), 0) + 1 }, draw), 'primary')),
        table(['Tên danh mục', 'Số sản phẩm', 'Thứ tự', 'Trên Mini App'], list.map((c) => ({ open: () => categoryDialog(c, draw), cells: [link(c.name, () => categoryDialog(c, draw)), num(c.products), num(c.position),
            c.visible ? tag('Đang hiện', 'ok') : h('td', {}, tag('Chưa hiện', 'warn'), sub('Chưa có sản phẩm nào khách thấy được'))] })), 'Chưa có danh mục nào. Mini App xếp mọi sản phẩm vào mục Khác.'));
    draw((await api('GET', '/store/categories')).items);
}

function categoryDialog(c, draw) {
    const dlg = dialog(c.id ? c.name : 'Thêm danh mục');
    const done = (res, text) => { dlg.close(); draw(res.items); toast(text); };
    const box = form([h('div', { className: 'grid' }, field('Tên danh mục', 'name', c.name, { required: true, maxLength: 40, placeholder: 'Bánh kẹo', hint: 'Khách thấy tên này. Nên ngắn, 1 đến 3 từ' }),
        field('Thứ tự', 'position', c.position, { type: 'number', required: true, min: 1, hint: 'Số nhỏ đứng trước' }))], 'Lưu danh mục', async (data) => {
        const res = await api(c.id ? 'PUT' : 'POST', `/store/categories${c.id ? `/${c.id}` : ''}`, data);
        delete box.dataset.dirty;
        done(res, 'Đã lưu danh mục');
    }, c.id ? [button('Xóa', async () => {
        if (await ask(`Xóa danh mục ${c.name}?`, `${c.products ? `${c.products} sản phẩm trong danh mục vẫn bán, Mini App xếp vào mục Khác cho tới khi bạn chọn danh mục mới. ` : ''}Banner đang mở danh mục này vẫn chạy nhưng bấm vào không mở gì.`, 'Xóa', true)) done(await api('DELETE', `/store/categories/${c.id}`), 'Đã xóa danh mục');
    }, 'danger')] : []);
    dlg.body.append(box);
}

/** Banner chạy ở trang chủ Mini App. Tải mỗi khi mở tab. */
async function showBanners(box) {
    const { items: categories } = await api('GET', '/store/categories');
    const draw = (list) => box.replaceChildren(
        h('div', { className: 'head' }, h('p', { className: 'muted' }, 'Dải ảnh chạy ở trang chủ Mini App, bật tối đa 10 banner. Ảnh dưới đây cắt đúng như khách thấy.'),
            button('Thêm banner', () => bannerDialog({ position: list.reduce((top, b) => Math.max(top, b.position), 0) + 1, active: true, link_type: 'none' }, draw), 'primary')),
        table(['Ảnh', 'Nội dung', 'Bấm vào mở', 'Thứ tự', 'Trạng thái'], list.map((b) => ({ open: () => bannerDialog(b, draw), cells: [bannerImage(b), link(b.alt, () => bannerDialog(b, draw)),
            h('td', {}, BANNER_LINKS[b.link_type], sub(b.link_type === 'line' ? categories.find((c) => String(c.id) === b.link_value)?.name : b.link_value)), num(b.position), b.active ? tag('Đang bật', 'ok') : tag('Đang tắt')] })), 'Chưa có banner nào. Trang chủ Mini App ẩn phần banner.'));
    draw((await api('GET', '/store/banners')).items);
}

function bannerImage(b) {
    const box = h('div', { className: 'banner-image' }, h('img', { src: b.preview, alt: b.alt, onerror: () => box.replaceChildren(sub('Ảnh không tải được. Kiểm tra link và quyền chia sẻ trên Drive.')) }));
    return box;
}

/** Mọi sản phẩm đang có trên Mini App, kể cả hết hàng. */
async function retailProducts() {
    const all = [];
    for (const status of ['selling', 'out']) {
        for (let page = 1, pages = 1; page <= pages; page++) {
            const data = await api('GET', `/store/products?${new URLSearchParams({ status, page })}`);
            pages = data.total_pages;
            all.push(...data.items);
        }
    }
    return all;
}

async function bannerDialog(b, draw) {
    const [products, { items: categories }] = await Promise.all([retailProducts(), api('GET', '/store/categories')]);
    const dlg = dialog(b.id ? 'Sửa banner' : 'Thêm banner');
    const done = (res, text) => { dlg.close(); draw(res.items); toast(text); };
    const target = h('div');
    const showTarget = (type, value = '') => {
        const options = { product: products.map((p) => [p.id, p.name]), line: categories.map((c) => [String(c.id), c.name]) }[type];
        if (!options) { target.replaceChildren(); return; }
        if (value && !options.some(([v]) => v === value)) options.unshift([value, `${value} (đã thôi bán lẻ)`]);
        target.replaceChildren(field(type === 'product' ? 'Sản phẩm' : 'Danh mục', 'link_value', value, { required: true, options: [['', 'Chọn trong danh sách'], ...options],
            hint: type === 'product' && !products.length && 'Chưa có sản phẩm nào bán lẻ. Đặt giá ở tab Sản phẩm trước' }));
    };
    showTarget(b.link_type, b.link_value);
    const box = form(clean([b.id && bannerImage(b),
        field('Link ảnh', 'image', b.image, { required: true, maxLength: 500, hint: 'Ảnh ngang 1080 x 480. File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết.' }),
        field('Nội dung banner bằng chữ', 'alt', b.alt, { required: true, maxLength: 150, hint: 'Đọc cho người khiếm thị và hiện khi ảnh hỏng, ví dụ Trà sen mới về' }),
        h('div', { className: 'grid' }, field('Khách bấm vào thì mở', 'link_type', b.link_type, { options: Object.entries(BANNER_LINKS), onchange: (e) => showTarget(e.target.value) }), target,
            field('Thứ tự', 'position', b.position, { type: 'number', required: true, min: 1, hint: 'Số nhỏ đứng trước' })),
        checkbox('Hiện trên Mini App', 'active', b.active)]), 'Lưu banner', async (data) => {
        const res = await api(b.id ? 'PUT' : 'POST', `/store/banners${b.id ? `/${b.id}` : ''}`, data);
        delete box.dataset.dirty;
        done(res, 'Đã lưu banner');
    }, b.id ? [button('Xóa', async () => {
        if (await ask('Xóa banner này?', 'Trang chủ Mini App thôi hiện banner này. Muốn ẩn tạm thì bỏ tích Hiện trên Mini App.', 'Xóa', true)) done(await api('DELETE', `/store/banners/${b.id}`), 'Đã xóa banner');
    }, 'danger')] : []);
    dlg.body.append(box);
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
            ...(o.reward ? [[`Đổi ${points(o.points_used)}: ${o.reward.name}`, '', '', num(o.reward.discount ? `-${money(o.reward.discount)}` : 'Quà tặng')]] : []),
            ['Phí giao hàng', '', '', num(money(o.shipping_fee))], [h('b', {}, 'Tổng cộng'), '', '', num(h('b', {}, money(o.total)))]], ''),
        o.points > 0 && alive && o.payment !== 'refunded' && h('p', { className: 'muted' }, `Khách được ${points(o.points)} khi đơn đã giao và đã thu tiền.`),
        h('div', { className: 'foot' }, h('div', { className: 'bar' },
            button('Lịch sử mua hàng', async () => buyerDialog((await api('GET', `/store/customers?q=${o.code}`)).items[0])),
            alive && o.status !== 'done' && button('Hủy đơn', async () => {
                if (await ask(`Hủy đơn ${o.code}?`, `Hàng được trả về tồn kho, điểm đã đổi trả lại khách và không mở lại đơn được.${o.payment === 'paid' ? ' Đơn đã thu tiền: hủy xong nhớ chuyển trả khách rồi bấm Đã hoàn tiền.' : ''}`, 'Hủy đơn', true)) await save({ status: 'canceled' });
            }, 'danger'),
            o.payment === 'paid' && button('Đã hoàn tiền', async () => {
                if (await ask('Đã trả tiền cho khách?', `Chỉ bấm sau khi đã chuyển trả ${money(o.total)}. Trang này không tự chuyển tiền.`, 'Đã hoàn tiền', true)) await save({ payment: 'refunded' });
            }),
            o.payment === 'unpaid' && alive && button('Đã nhận tiền', async () => {
                if (await ask(`Đã nhận đủ ${money(o.total)}?`, 'Khách sẽ thấy đơn đã thanh toán. Bấm nhầm thì không đổi lại thành chưa thu được.', 'Đã nhận tiền')) await save({ payment: 'paid' });
            }),
            next && button(next[1], () => save({ status: next[0] }), 'primary')))));
}

/** Logo đang dùng, đặt trên nền xanh như đầu trang chủ Mini App. */
function logoImage(src) {
    const box = h('div', { className: 'logo-image' }, h('img', { src, alt: 'Logo cửa hàng', onerror: () => box.replaceWith(h('p', { className: 'notice error' }, 'Logo không tải được. Kiểm tra link và quyền chia sẻ trên Drive.')) }));
    return box;
}

function storeSettingsForm(c, reload) {
    const secret = (label, name, hint) => field(label, name, '', { type: 'password', autocomplete: 'off', placeholder: c[`has_${name}`] ? 'Đã lưu, bỏ trống để giữ' : '', hint });
    const box = form(clean([
        checkbox('Mở cửa hàng', 'enabled', c.enabled, 'Tắt thì người mua không xem và đặt hàng được, đơn cũ vẫn xem được.'),
        h('div', { className: 'grid' }, field('Tên cửa hàng', 'name', c.name, { maxLength: 100 }), field('Số điện thoại', 'phone', c.phone, { inputMode: 'tel', hint: 'Người mua bấm để gọi' }),
            field('Link logo', 'logo', c.logo, { maxLength: 500, hint: 'Hiện cạnh tên cửa hàng trên Mini App. Dùng ảnh vuông, nền trong suốt hoặc trắng. File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết. Bỏ trống thì dùng logo có sẵn trong app' }),
            field('Phí giao hàng (đồng)', 'shipping_fee', c.shipping_fee, { type: 'number', min: 0, step: 1000, hint: 'Một mức cho mọi đơn' }),
            field('Số tiền được 1 điểm (đồng)', 'point_spend', c.point_spend, { type: 'number', min: 0, hint: 'Ví dụ 10000: mua 150.000đ được 15 điểm. 0 là không tích điểm. Chỉ áp dụng cho đơn mới' })),
        c.logo_preview && logoImage(c.logo_preview),
        h('h3', {}, 'Tài khoản nhận chuyển khoản'),
        h('p', { className: 'muted' }, 'Riêng cho bán lẻ, khác tài khoản thu tiền gia hạn ở mục Doanh thu. Nhân viên tự kiểm tra tiền về rồi bấm Đã nhận tiền trong đơn.'),
        h('div', { className: 'grid' }, field('Ngân hàng', 'bank_bin', c.bank_bin, { options: [['', 'Chọn ngân hàng'], ...Object.entries(c.banks)] }),
            field('Số tài khoản', 'account_no', c.account_no, { inputMode: 'numeric', pattern: '[0-9]{4,20}' }), field('Tên chủ tài khoản', 'account_name', c.account_name, { maxLength: 60, hint: 'Viết không dấu như trên thẻ' })),
        h('h3', {}, 'Nối Zalo'),
        h('ol', { className: 'steps' },
            h('li', {}, 'Trong trang quản lý Mini App, mở Checkout SDK, thêm hai cách thanh toán: COD và Chuyển khoản ngân hàng (điền đúng tài khoản ở trên).'),
            h('li', {}, 'Ô Notify URL của cả hai dán địa chỉ ', h('code', {}, c.notify_url), '.'), h('li', {}, 'Chép các khóa về đây.')),
        h('div', { className: 'grid' }, field('Mini App ID', 'app_id', c.app_id, { inputMode: 'numeric' }), secret('App Secret', 'app_secret', 'Của Zalo App, ở developers.zalo.me'), secret('Private Key', 'private_key', 'Ở cấu hình chung của Checkout SDK')),
        checkbox('Chạy thử thanh toán', 'sandbox', c.sandbox, 'Dùng COD_SANDBOX và BANK_SANDBOX, chỉ người phát triển Mini App thấy. Bán thật thì bỏ tích.')]), 'Lưu cài đặt cửa hàng', async (data) => {
        await api('PUT', '/store/settings', data);
        delete box.dataset.dirty;
        toast('Đã lưu cài đặt cửa hàng');
        await reload();
    });
    return box;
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

/**
 * Ba ô bán lẻ: giá, tồn kho, danh mục. Dùng ở tab Bán lẻ, cửa sổ ở trang Bán lẻ và form thêm sản phẩm.
 * Tên ô có chữ retail_ để không lẫn với giá, kho gợi ý đăng Shopee trong cùng form.
 */
function retailFields(p, categories) {
    const name = field('Tên danh mục mới', 'retail_category_name', '', { required: true, maxLength: 40, placeholder: 'Bánh kẹo', hint: 'Đứng cuối menu, đổi thứ tự ở Bán lẻ, tab Danh mục' });
    const input = name.querySelector('input');
    const pick = (value) => { name.hidden = input.disabled = value !== 'new'; if (value === 'new') input.focus(); };
    // Chưa bán lẻ thì chọn sẵn danh mục trùng tên dòng sản phẩm
    const current = (p.retail ? p.retail.category_id : categories.find((c) => c.name === p.product_line)?.id) ?? '';
    pick(current);
    return h('div', { className: 'grid' }, field('Giá bán lẻ (đồng)', 'retail_price', p.retail?.price, { type: 'number', min: 1000, hint: 'Bỏ trống là không bán lẻ' }),
        field('Tồn kho', 'retail_stock', p.retail?.stock, { type: 'number', min: 0, hint: 'Tự trừ khi có đơn, tự cộng khi hủy đơn' }),
        field('Danh mục trên Mini App', 'retail_category', current, { options: [['', 'Chưa xếp'], ...categories.map((c) => [c.id, c.name]), ['new', '+ Thêm danh mục mới']],
            onchange: (e) => pick(e.target.value), hint: 'Chưa xếp thì Mini App để ở mục Khác' }), name);
}

/** Lấy ba ô bán lẻ ra khỏi data của form, tạo danh mục mới nếu cần. Trả dữ liệu cho API retail. */
async function takeRetail(data, creating = false) {
    const { retail_price: price, retail_stock: stock, retail_category: category, retail_category_name: name } = data;
    for (const key of Object.keys(data)) if (key.startsWith('retail_')) delete data[key];
    const stop = (text, input) => { throw Object.assign(new Error(text), { input: document.querySelector(`dialog[open] [name=${input}]`) }); };
    if (price && !stock) stop('Điền tồn kho để bán lẻ sản phẩm này. Hết hàng thì điền 0.', 'retail_stock');
    if (!price && (category === 'new' || (creating && category))) stop('Điền giá bán lẻ thì sản phẩm mới vào được danh mục trên Mini App.', 'retail_price');
    let id = category && Number(category);
    if (category === 'new') {
        const wanted = name.trim().toLowerCase();
        const find = (items) => items.find((c) => c.name.toLowerCase() === wanted)?.id;
        const { items } = await api('GET', '/store/categories');
        id = find(items);       // có sẵn tên này, kể cả vừa tạo ở lần bấm lưu bị lỗi trước đó, thì dùng luôn
        id ??= find((await api('POST', '/store/categories', { name, position: items.reduce((top, c) => Math.max(top, c.position), 0) + 1 })).items);
    }
    return { price: price && Number(price), stock: stock && Number(stock), category_id: id };
}

/** Tab Bán lẻ trong cửa sổ sản phẩm của Kho hàng, và cửa sổ ở tab Sản phẩm của trang Bán lẻ. */
const retailForm = (p, categories, refresh, extra = []) => form([h('p', { className: 'muted' }, 'Giá và tồn kho trên Zalo Mini App, tách khỏi giá gợi ý đăng Shopee. Mini App dùng tên và mô tả của bộ 1 trong đợt đang dùng.'),
    retailFields(p, categories)], 'Lưu giá bán lẻ', async (data) => {
    const retail = await takeRetail(data);
    await api('PUT', `/products/${p.id}/retail`, retail);
    toast(retail.price ? 'Đã lưu giá bán lẻ' : 'Đã thôi bán lẻ sản phẩm này');
    await refresh();
}, extra);
