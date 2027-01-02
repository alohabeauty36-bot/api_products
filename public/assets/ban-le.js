'use strict';
// Bán lẻ trên Zalo Mini App: danh sách đơn (cửa sổ đơn ở don-hang.js), sản phẩm đang bán, danh mục, khách hàng, đánh giá, quà đổi điểm, mã giảm giá, banner, cài đặt cửa hàng; tab Bán lẻ trong cửa sổ sản phẩm.

const storeFilter = { q: '', status: 'new', source: '' };
const retailFilter = { q: '', status: '' };
const RETAIL_STATES = { selling: ['Đang bán', 'ok'], out: ['Hết hàng', 'warn'], blocked: ['Khách chưa thấy', 'bad'], none: ['Không bán', ''] };
const BANNER_LINKS = { none: 'Không mở gì', product: 'Một sản phẩm', line: 'Một danh mục', points: 'Màn hình Điểm' };
const COUPON_STATES = { running: ['Đang chạy', 'ok'], off: ['Đang tắt', ''], ended: ['Hết hạn', 'warn'], out: ['Hết lượt', 'warn'] };
const HIDE_REASONS = ['Lời lẽ thô tục, xúc phạm', 'Có thông tin cá nhân', 'Quảng cáo, spam', 'Không nói về sản phẩm'];
const starText = (n) => h('span', { className: 'stars', ariaLabel: `${n} trên 5 sao` }, '★'.repeat(n), h('i', {}, '★'.repeat(5 - n)));
const points = (n) => `${n.toLocaleString('vi-VN')} điểm`;

/** Lọc đơn và khách theo nơi đặt hàng. */
const SOURCE_FILTER = { name: 'source', label: 'Nguồn', options: [['', 'Zalo và Web'], ['zalo', 'Chỉ Zalo'], ['web', 'Chỉ Web']] };

/** Danh sách đơn: mọi đơn ở trang Bán lẻ, hoặc đơn của một khách khi filter có buyer. */
/** Đơn hàng. Danh sách chính có ô chọn để xác nhận, in phiếu nhiều đơn; lịch sử mua của một khách thì không. */
function orderList(filter) {
    const picks = filter.buyer ? null : orderPicks();
    return listBox({ path: '/store/orders', filter, picks: filter.buyer ? null : SOURCE_FILTER, search: 'Tìm mã đơn, 4 số cuối hoặc số điện thoại', nested: true, loaded: picks?.loaded, tools: picks?.bar,
        states: [['new', 'Chờ xác nhận', 'new'], ['confirmed', 'Đã xác nhận', 'confirmed'], ['shipping', 'Đang giao', 'shipping'], ['done', 'Đã giao', 'done'], ['canceled', 'Đã hủy', 'canceled'], ['debt', 'Giao rồi, chưa thu tiền', 'debt'], ['owed', 'Hủy rồi, chưa hoàn tiền', 'owed'], ['', 'Tất cả', 'total']],
        heads: [...(picks ? [picks.all] : []), 'Đơn', 'Người nhận', 'Tổng tiền', 'Thanh toán', 'Trạng thái'], empty: 'Chưa có đơn nào.',
        row: (o, again) => ({ open: () => orderDialog(o.id, again), cells: [...(picks ? [picks.box(o)] : []), h('td', {}, link(o.code, () => orderDialog(o.id, again)), ' ', tag(...ORDER_SOURCES[o.source]), sub(time(o.created_at))),
            h('td', {}, o.receiver.name, sub(o.receiver.phone)), num(money(o.total)), h('td', {}, METHODS[o.method], ' ', tag(...PAID[o.payment])), h('td', {}, tag(...ORDER_STATES[o.status]), sub(o.tracking_code))] }) });
}

/** Các đơn đang chọn trong trang đang xem. Danh sách tự tải lại 30 giây một lần nên giữ theo mã, đơn không còn trong trang thì bỏ chọn. */
function orderPicks() {
    const ids = new Set();
    let items = [];
    let reload;
    const bar = h('div', { className: 'bar picked', hidden: true });
    const every = h('input', { type: 'checkbox', ariaLabel: 'Chọn mọi đơn trong trang này', onchange: () => {
        items.forEach((o) => (every.checked ? ids.add(o.id) : ids.delete(o.id)));
        document.querySelectorAll('.pick input[data-order]').forEach((el) => { el.checked = ids.has(Number(el.dataset.order)); });
        paint();
    } });
    const chosen = () => items.filter((o) => ids.has(o.id));
    const paint = () => {
        const list = chosen();
        const fresh = list.filter((o) => o.status === 'new' && o.payment !== 'refunded');
        const slips = list.filter((o) => o.status !== 'canceled' && !o.erase_at);
        every.checked = items.length > 0 && list.length === items.length;
        every.indeterminate = list.length > 0 && !every.checked;
        bar.hidden = !list.length;
        bar.replaceChildren(h('b', {}, `Đang chọn ${list.length} đơn`), ...clean([slips.length > 0 && button(`In ${slips.length} phiếu giao`, () => printSlips(slips)),
            fresh.length > 0 && button(`Xác nhận ${fresh.length} đơn`, () => confirm(fresh), 'primary')]));
    };
    async function confirm(list) {
        const unsure = list.filter((o) => o.source === 'zalo' && !o.zalo_done && o.payment === 'unpaid').length;
        const owing = list.filter((o) => o.method === 'bank' && o.payment === 'unpaid').length;
        const text = [unsure && `${unsure} đơn Zalo chưa báo khách xong bước thanh toán, nên gọi khách trước.`, owing && `${owing} đơn chuyển khoản chưa nhận được tiền.`, 'Xác nhận rồi thì khách không tự hủy được nữa.'].filter(Boolean).join(' ');
        if (!(await ask(`Xác nhận ${list.length} đơn?`, text, `Xác nhận ${list.length} đơn`))) return;
        const r = await api('POST', '/store/orders/confirm', { ids: list.map((o) => o.id) });
        ids.clear();
        toast([`Đã xác nhận ${r.confirmed} đơn.`, r.skipped.length && `Bỏ qua ${r.skipped.map((s) => `${s.code} (${s.reason})`).join(', ')}.`].filter(Boolean).join(' '), r.skipped.length > 0);
        watchOrders.check();
        await reload();
    }
    return { bar, all: h('label', { className: 'pick-all', title: 'Chọn mọi đơn trong trang này' }, every),
        loaded: (list, again) => {
            items = list;
            reload = again;
            const here = new Set(list.map((o) => o.id));
            [...ids].forEach((id) => here.has(id) || ids.delete(id));
            paint();
        },
        box: (o) => {
            const input = h('input', { type: 'checkbox', checked: ids.has(o.id), ariaLabel: `Chọn đơn ${o.code}`, onchange: () => { input.checked ? ids.add(o.id) : ids.delete(o.id); paint(); } });
            input.dataset.order = o.id;
            return h('td', { className: 'pick' }, h('label', {}, input));
        } };
}

/** Mỗi tab cần một quyền; chủ thấy hết. Tab nào không có quyền thì không tải dữ liệu của tab đó. */
async function showStore(main, tab) {
    const owner = !settings.permissions;
    const none = { nodes: [], load: async () => {} };
    const [conf, orders, goods, buyers, reviews, rewards] = await Promise.all([owner ? api('GET', '/store/settings') : settings.store, can('orders') ? orderList(storeFilter) : none, can('catalog') ? retailList() : none,
        can('orders') ? buyerList() : none, can('orders') ? reviewList() : none, can('catalog') ? api('GET', '/store/rewards') : { items: [] }]);
    if (owner) settings.store = conf;
    const late = h('div');
    const checkLate = async () => {
        const d = await quiet('/store/orders?status=new');
        late.replaceChildren(...(d?.overdue && !d.hold_hours ? [h('div', { className: 'notice act' }, `${d.overdue} đơn chuyển khoản chờ tiền quá 2 ngày, hàng vẫn đang giữ cho các đơn này. Hủy bớt${owner ? ', hoặc đặt số giờ tự hủy.' : '.'}`,
            owner && button('Đặt giờ tự hủy', () => reveal(setup.querySelector('[name=hold_hours]'))))] : []));
    };
    const list = h('div', {}, late, orders.nodes);
    const items = h('div', {}, !conf.enabled && h('div', { className: 'notice act' }, 'Cửa hàng chưa mở nên Mini App báo "Cửa hàng đang tạm nghỉ" và chưa hiện sản phẩm nào.', owner && button('Mở Cài đặt cửa hàng', () => reveal(setup.querySelector('[name=enabled]')))),
        h('div', { className: 'head' }, h('p', { className: 'muted' }, 'Bấm vào sản phẩm để đặt giá và tồn kho. Sản phẩm có giá, còn hàng thì hiện trên Mini App ngay.'),
            can('products') && button('Thêm sản phẩm', () => productDialog(null, goods.load, '', true), 'primary')), goods.nodes);
    const people = h('div', {}, h('p', { className: 'muted' }, `Khách thân thiết là khách có từ 2 đơn đã giao và đã thu tiền, ai mua nhiều đứng trước. Lâu chưa quay lại là khách từng mua mà 60 ngày chưa đặt đơn mới.${owner ? ' Bấm vào khách để nhắn cảm ơn hoặc tặng voucher. Voucher chỉ tặng được khách đã đồng ý nhận tin ưu đãi, khi đặt hàng hoặc ở mục Tài khoản của Mini App.' : ''}`), buyers.nodes);
    const opinions = h('div', {}, h('p', { className: 'muted' }, 'Chỉ khách có đơn Đã giao mới chấm sao và bình luận được, mỗi khách một đánh giá cho mỗi sản phẩm. Đánh giá hiện trên Mini App ngay, kèm tên đã che.'), reviews.nodes);
    const gifts = rewardList(rewards.items, conf.point_spend);
    const banners = h('div');
    const coupons = h('div');
    const groups = h('div');
    const report = h('div');
    const news = h('div');
    const site = h('div');
    // Tải lại mỗi lần mở tab: xếp sản phẩm, sửa danh mục ở tab này làm đổi số liệu ở tab kia
    const refresh = (key) => {
        if (key === 'san-pham') goods.load().catch((err) => toast(err.message, true));
        if (key === 'don-hang') checkLate();
        if (key === 'danh-gia') reviews.load().catch((err) => toast(err.message, true));
        const [box, show] = { 'danh-muc': [groups, showCategories], banner: [banners, showBanners], 'ma-giam-gia': [coupons, showCoupons], 'doanh-thu': [report, showReport], 'tin-tuc': [news, showArticles], website: [site, showSite] }[key] ?? [];
        show?.(box).catch((err) => box.replaceChildren(h('p', { className: 'notice error' }, err.message)));
    };
    const setup = owner && h('div', {}, storeSettingsForm(conf, () => open('store', 'cai-dat')), clean([conf.dev_machine && testTokenBox()]));
    const view = tabs([can('orders') && { key: 'don-hang', label: 'Đơn hàng', panel: list }, can('catalog') && { key: 'san-pham', label: 'Sản phẩm', panel: items }, can('catalog') && { key: 'danh-muc', label: 'Danh mục', panel: groups },
        can('orders') && { key: 'khach-hang', label: 'Khách hàng', panel: people }, can('orders') && { key: 'danh-gia', label: 'Đánh giá', panel: opinions }, can('report') && { key: 'doanh-thu', label: 'Doanh thu', panel: report },
        can('catalog') && { key: 'doi-diem', label: 'Quà đổi điểm', panel: gifts }, can('catalog') && { key: 'ma-giam-gia', label: 'Mã giảm giá', panel: coupons }, can('catalog') && { key: 'banner', label: 'Banner', panel: banners }, owner && { key: 'tin-tuc', label: 'Tin tức', panel: news }, owner && { key: 'website', label: 'Website', panel: site },
        owner && { key: 'cai-dat', label: conf.enabled ? 'Cài đặt cửa hàng' : 'Cài đặt cửa hàng (chưa mở)', panel: setup }], tab, (key) => { setTab('store', key); refresh(key); });
    if (view.current !== 'san-pham') refresh(view.current);
    const shown = [[list, 'orders'], [items, 'catalog'], [groups, 'catalog'], [people, 'orders'], [opinions, 'orders'], [report, 'report'], [gifts, 'catalog'], [coupons, 'catalog'], [banners, 'catalog']].filter(([, need]) => can(need)).map(([panel]) => panel);
    main.replaceChildren(pageHead('Bán lẻ', `Sản phẩm và đơn hàng trên Zalo Mini App và website.${can('orders') ? ' Danh sách đơn tự cập nhật 30 giây một lần.' : ''}`), view.bar, ...shown, ...clean([owner && news, owner && site, setup]));
    clearInterval(logTimer);
    if (can('orders')) logTimer = setInterval(() => orders.load().catch(() => { /* mất mạng: lần sau thử lại */ }), 30000);
}

/** Mọi sản phẩm trong kho, đặt giá bán lẻ tại chỗ. Tên, mô tả, ảnh sửa ở cửa sổ sản phẩm của Kho hàng. */
const retailList = () => listBox({ path: '/store/products', filter: retailFilter, search: 'Tìm tên, mã sản phẩm, SKU', nested: true,
    states: [['', 'Tất cả', 'total'], ['selling', 'Đang bán', 'selling'], ['low', 'Sắp hết', 'low'], ['out', 'Hết hàng', 'out'], ['blocked', 'Khách chưa thấy', 'blocked'], ['none', 'Không bán', 'none']],
    heads: ['Sản phẩm', 'Danh mục', 'Giá bán lẻ', 'Tồn kho', 'Trạng thái'], empty: 'Kho chưa có sản phẩm nào. Bấm Thêm sản phẩm để tạo.',
    row: (p, reload) => ({ open: () => retailDialog(p, reload), cells: [h('td', {}, link(p.name || p.id, () => retailDialog(p, reload)), p.name && sub(p.id)),
        p.category || (p.retail && h('span', { className: 'muted' }, 'Chưa xếp')) || '', retailPrice(p.retail), num(p.retail?.stock ?? '', p.low && sub(lowText(p.retail))), h('td', {}, tag(...RETAIL_STATES[p.state]), p.state === 'blocked' && sub(p.problem))] }) });

/** Ô giá trong danh sách. Bán theo phân loại thì ghi khoảng giá và số loại. */
function retailPrice(r) {
    if (!r?.variants.length) return num(r ? money(r.on_sale ? r.sale_price : r.price) : '', r?.on_sale && sub(`giá gốc ${money(r.price)}`));
    const prices = r.variants.map((v) => (r.on_sale && v.sale_price) || v.price);
    const [low, high] = [Math.min(...prices), Math.max(...prices)];
    return num(low === high ? money(low) : `${money(low)} - ${money(high)}`, sub(`${r.variants.length} phân loại`));
}
/** Bán theo phân loại thì nói rõ loại nào sắp hết. */
function lowText(r) {
    const low = r.variants.filter((v) => v.stock <= settings.store.low_stock);
    return low.length ? low.map((v) => (v.stock ? `${v.name} còn ${v.stock}` : `${v.name} đã hết`)).join(', ') : 'Sắp hết';
}

async function retailDialog(p, reload) {
    const [{ items: categories }, plants] = await Promise.all([api('GET', '/store/categories'), plantArticles()]);
    const dlg = dialog(p.name || p.id, { note: `Mã ${p.id}` });
    dlg.body.append(...clean([p.problem && h('p', { className: 'notice' }, `Khách chưa thấy sản phẩm này. ${p.problem}`), retailForm(p, categories, plants, async () => { dlg.close(); await reload(); },
        can('products') ? [button('Sửa tên, mô tả, ảnh', async () => { dlg.close(); await productDialog(p.id, reload, 'noi-dung'); })] : [])]));
}

const buyerList = () => listBox({ path: '/store/customers', filter: { q: '', status: '', source: '' }, picks: SOURCE_FILTER, search: 'Tìm khách bằng số điện thoại hoặc mã đơn', nested: true,
    states: [['', 'Tất cả', 'total'], ['loyal', 'Khách thân thiết', 'loyal'], ['away', 'Lâu chưa quay lại', 'away'], ['agreed', 'Đồng ý nhận ưu đãi', 'agreed']],
    heads: ['Khách', 'Số đơn', 'Đã mua', 'Điểm còn lại', 'Mua gần nhất', 'Nhắn gần nhất'], empty: 'Chưa có khách nào mua hàng.',
    row: (c, reload) => ({ open: () => buyerDialog(c, reload), cells: [h('td', {}, link(c.name, () => buyerDialog(c, reload)), c.sources.map((s) => [' ', tag(...ORDER_SOURCES[s])]), c.tier && [' ', tag(`Hạng ${c.tier}`, 'ok')], sub(c.phone), sub(BUYER_KINDS[c.kind])), num(c.orders), num(money(c.spent)), num(points(c.points)), time(c.last_at),
        h('td', {}, c.stopped ? tag('Không nhận tin', 'warn') : c.agreed_at && tag('Nhận ưu đãi', 'ok'), ' ', c.contact && day(c.contact.at), c.contact && sub(contactText(c.contact)))] }) });

/** Khách này nhận được tin gì, và làm sao để tặng được voucher. */
const offersText = (c) => (c.stopped_self ? 'Khách đã tắt tin ưu đãi trong Mini App. Chỉ khách bật lại được, ở mục Tài khoản.' : c.stopped ? 'Khách đã báo không muốn nhận tin cảm ơn, voucher. Khách bật lại được ở mục Tài khoản của Mini App.'
    : !c.agreed_at ? 'Chưa tặng voucher được vì khách chưa đồng ý nhận tin ưu đãi. Khách chọn khi đặt đơn tới, hoặc ở mục Tài khoản của Mini App.'
        : `Khách đồng ý nhận tin ưu đãi ngày ${day(c.agreed_at)}. ${c.offers_left ? `Tháng này còn tặng được ${c.offers_left} voucher.` : 'Tháng này đã tặng đủ số voucher đã hứa với khách, sang tháng sau tặng tiếp.'}`);

const contactText = (t) => (t.kind === 'voucher' ? `Tặng mã ${t.code}, ${t.used ? 'đã dùng' : 'chưa dùng'}` : 'Cảm ơn');

async function buyerDialog(c, reload) {
    const orders = await orderList({ q: '', status: '', buyer: c.buyer });
    const owner = !settings.permissions;
    const dlg = dialog(c.name, { note: `${c.phone}, đã mua ${money(c.spent)}, còn ${points(c.points)}. ${BUYER_KINDS[c.kind]}.` });
    const again = async () => { dlg.close(); await reload(); };
    const stop = async (stopped) => {
        await api('POST', '/store/customers/stop', { buyer: c.buyer, stopped });
        toast(stopped ? 'Đã đánh dấu khách không nhận tin' : 'Đã bỏ đánh dấu');
        await again();
    };
    dlg.body.append(h('div', {}, owner && h('div', { className: 'bar gap' }, ...clean(c.stopped ? [!c.stopped_self && button('Bỏ đánh dấu nhầm', () => stop(false))]
        : [button('Nhắn cảm ơn', () => contactBuyer(c, 'thanks', null, again), 'primary'), c.agreed_at && c.offers_left > 0 && button('Tặng voucher', () => voucherDialog(c, again)), button('Khách không muốn nhận tin', () => stop(true))])),
        owner && h('p', { className: 'muted' }, offersText(c)),
        h('div', {}, orders.nodes)), ...clean([owner && h('div', { className: 'foot' }, h('div', { className: 'bar' }, button('Xóa dữ liệu khách', () => eraseBuyer(c, dlg), 'danger')))]));
}

/** Đặt mức voucher tặng riêng một khách. Gợi ý theo quà cảm ơn trong Cài đặt cửa hàng nếu có. */
function voucherDialog(c, again) {
    const s = settings.store;
    const dlg = dialog(`Tặng voucher cho ${c.name}`, { note: `Chỉ khách này dùng được, một lần. ${c.kind === 'guest' ? 'Khách mua web không tài khoản nên chỉ biết mã khi bạn gửi tin, và phải đặt bằng đúng số điện thoại này.' : `Mã hiện ngay trong ${c.kind === 'web' ? 'tài khoản web' : 'Mini App'} của khách, kể cả khi bạn chưa gửi tin.`}` });
    const box = form(clean([c.contact && h('p', { className: 'notice' }, `Lần nhắn gần nhất: ${day(c.contact.at)}. ${contactText(c.contact)}.`),
        h('div', { className: 'grid' }, field('Số tiền giảm (đồng)', 'discount', s.thanks_discount || 20000, { type: 'number', required: true, min: 1000 }),
            field('Đơn tối thiểu (đồng)', 'min_goods', s.thanks_discount ? s.thanks_min : 150000, { type: 'number', required: true, min: 1001, hint: 'Tiền hàng chưa gồm phí giao, phải lớn hơn số tiền giảm' }),
            field('Dùng trong (ngày)', 'days', s.thanks_days || 30, { type: 'number', required: true, min: 1, max: 365, hint: 'Tính từ hôm nay' }))]), 'Tạo voucher và soạn tin', async (data) => {
        await contactBuyer(c, 'voucher', data, async () => { delete box.dataset.dirty; dlg.close(); await again(); });
    });
    dlg.body.append(box);
}

/** Ghi lần nhắn, rồi đưa tin soạn sẵn để chủ cửa hàng gửi từ Zalo của mình. */
async function contactBuyer(c, kind, data, again) {
    const { coupon } = await api('POST', '/store/customers/contact', { ...data, buyer: c.buyer, kind });
    try { await again(); } catch (err) { toast(err.message, true); }       // voucher đã tạo rồi, danh sách tải lại hỏng thì vẫn phải đưa tin
    const shop = settings.store.name || 'Cửa hàng';
    const onWeb = c.kind === 'guest' || c.kind === 'web';
    const text = coupon ? `Chào ${c.name}, ${shop} cảm ơn bạn đã ủng hộ. Tặng riêng bạn mã ${coupon.code} giảm ${money(coupon.discount)} cho đơn từ ${money(coupon.min_goods)}, dùng đến hết ngày ${day(coupon.ends_at)}. ${onWeb ? `Bạn vào ${settings.store.web_url || 'website của cửa hàng'}, ${c.kind === 'guest' ? `nhập mã này và đặt bằng số ${c.phone}` : 'đăng nhập rồi chọn mã này khi đặt hàng'} nhé. Không muốn nhận tin ưu đãi nữa, bạn trả lời Dừng.` : `Bạn mở Mini App ${shop}, chọn mã này khi đặt hàng nhé. Không muốn nhận tin ưu đãi nữa, bạn trả lời Dừng hoặc tắt ở mục Tài khoản trong Mini App.`}`
        : `Chào ${c.name}, ${shop} cảm ơn bạn đã tin tưởng ủng hộ. Bạn dùng sản phẩm có hài lòng không? Cần góp ý hay hỗ trợ gì, bạn cứ nhắn shop nhé.`;
    const dlg = dialog(coupon ? `Đã tạo voucher ${coupon.code}` : `Nhắn cảm ơn ${c.name}`, { note: 'Sửa tin nếu cần, bấm nút dưới đây để chép tin và mở Zalo của khách, rồi dán vào khung chat và gửi, trong khoảng 7 đến 22 giờ. Khách chặn tin từ người lạ thì gọi điện cho khách.' });
    const box = field('Tin gửi khách', '', text, { type: 'textarea', rows: 6 });
    const copy = () => {
        const area = box.querySelector('textarea');
        area.select();
        // Chép ngay trong lúc bấm: chờ xong mới chép thì trang đã chuyển sang Zalo
        if (!document.execCommand('copy')) navigator.clipboard?.writeText(area.value).catch(() => toast('Trình duyệt không cho chép. Bôi đen tin rồi bấm Ctrl+C.', true));
        toast('Đã chép tin, dán vào khung chat Zalo');
    };
    dlg.body.append(h('div', {}, box, h('div', { className: 'bar gap' }, h('a', { className: 'button primary', href: `https://zalo.me/${c.phone}`, target: '_blank', rel: 'noopener noreferrer', onclick: copy }, 'Chép tin và mở Zalo'), button('Chỉ chép tin', copy))));
}

/** Xóa theo yêu cầu của khách, chỉ chủ cửa hàng làm được. Xong thì đưa sẵn câu trả lời khách. */
async function eraseBuyer(c, dlg) {
    if (!(await ask(`Xóa dữ liệu của ${c.name}?`, `Hỏi khách một mã đơn trước để chắc đúng người. Khách mất ${points(c.points)}, mọi đánh giá đã viết và không xem lại được đơn cũ. Đơn đã bán giữ tên, số điện thoại, địa chỉ đủ 3 năm theo luật nhưng ẩn đi, tới hạn máy chủ tự xóa. Không hoàn tác được.`, 'Xóa dữ liệu', true))) return;
    const r = await api('POST', '/store/customers/erase', { buyer: c.buyer });
    dlg.close();
    const reply = [`Cửa hàng đã xóa dữ liệu của bạn theo yêu cầu: ${c.kind === 'zalo' ? 'liên kết với tài khoản Zalo' : 'tài khoản'}, điểm, đánh giá sản phẩm và ghi chú trong đơn.`,
        r.held ? `Tên, số điện thoại, địa chỉ nhận hàng của ${r.held} đơn đã mua phải giữ 3 năm kể từ ngày đặt theo luật về dữ liệu giao dịch. Cửa hàng chỉ giữ cho mục đích đó, chậm nhất ${day(r.held_until)} sẽ xóa hết.` : 'Tên, số điện thoại, địa chỉ nhận hàng cũng đã xóa hết.',
        'Thông tin nhận hàng lưu trên điện thoại thì bạn xóa ở Tài khoản, mục Thông tin nhận hàng.'].join(' ');
    const done = dialog('Đã xóa dữ liệu khách', { note: 'Gửi khách câu trả lời dưới đây. Nếu bạn đã tải file Excel hay in phiếu giao có tên khách này thì xóa hoặc hủy các bản đó.' });
    const box = field('Tin trả lời khách', '', reply, { type: 'textarea', readOnly: true });
    done.body.append(box, button('Chép tin', async () => {
        box.querySelector('textarea').select();
        try { await navigator.clipboard.writeText(reply); } catch { document.execCommand('copy'); }
        toast('Đã chép tin trả lời');
    }, 'primary'));
    await open('store', 'khach-hang');
}

const reviewList = () => listBox({ path: '/store/reviews', filter: { q: '', status: '' }, search: 'Tìm chữ trong bình luận, mã sản phẩm, mã đơn', nested: true,
    states: [['', 'Tất cả', 'total'], ['low', 'Từ 3 sao trở xuống', 'low'], ['hidden', 'Đang ẩn', 'hidden']],
    heads: ['Đánh giá', 'Sản phẩm', 'Khách', 'Trạng thái'], empty: 'Chưa có đánh giá nào. Khách đánh giá được sau khi đơn chuyển sang Đã giao.',
    row: (r, reload) => ({ open: () => reviewDialog(r, reload), cells: [h('td', {}, link(starText(r.stars), () => reviewDialog(r, reload)), r.comment && h('div', { className: 'review-text' }, r.comment)),
        r.product, h('td', {}, r.name || 'Ẩn tên', sub(time(r.created_at))), h('td', {}, r.hidden_at ? tag('Đang ẩn', 'bad') : tag('Đang hiện', 'ok'), r.hidden_at && sub(r.hidden_reason))] }) });

/** Xem trọn một đánh giá, ẩn khi vi phạm hoặc hiện lại. */
function reviewDialog(r, reload) {
    const dlg = dialog(r.product, { note: `${r.name || 'Khách ẩn tên'}, ${time(r.created_at)}` });
    const save = async (change, text) => { await api('PATCH', `/store/reviews/${r.id}`, change); dlg.close(); toast(text); await reload(); };
    dlg.body.append(h('p', {}, starText(r.stars)), h('p', { className: 'review-full' }, r.comment || 'Khách chỉ chấm sao, không bình luận.'),
        h('div', { className: 'bar gap' }, button(`Xem đơn ${r.order_code}`, () => orderDialog(r.order_id, reload))));
    if (r.hidden_at) {
        dlg.body.append(h('p', { className: 'notice' }, `${r.hidden_by} đã ẩn lúc ${time(r.hidden_at)}. Lý do: ${r.hidden_reason}`),
            h('div', { className: 'foot' }, h('div', { className: 'bar' }, button('Hiện lại đánh giá', () => save({ hidden: false }, 'Đã hiện lại đánh giá'), 'primary'))));
        return;
    }
    const other = field('Lý do khác', 'other', '', { required: true, maxLength: 200 });
    const input = other.querySelector('input');
    const pick = (value) => { other.hidden = input.disabled = value !== 'other'; };
    pick('');
    dlg.body.append(h('h3', {}, 'Ẩn đánh giá'), form([h('p', { className: 'notice' }, 'Chỉ ẩn đánh giá vi phạm pháp luật hoặc trái đạo đức xã hội. Luật không cho ẩn đánh giá chỉ vì khách chê. Gặp đánh giá thấp thì mở đơn, gọi khách để xử lý, khách tự sửa được đánh giá.'),
        field('Lý do', 'reason', '', { required: true, options: [['', 'Chọn lý do'], ...HIDE_REASONS.map((t) => [t, t]), ['other', 'Lý do khác']], onchange: (e) => pick(e.target.value), hint: 'Khách viết đánh giá thấy lý do này' }), other], 'Ẩn đánh giá',
        async (d) => { await save({ hidden: true, reason: d.reason === 'other' ? d.other : d.reason }, 'Đã ẩn đánh giá'); }));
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

/** Mã giảm giá của cửa hàng. Tải mỗi khi mở tab để số lượt đã dùng luôn mới. */
async function showCoupons(box) {
    const draw = ({ items, thanks, wheel, care }) => box.replaceChildren(
        h('div', { className: 'head' }, h('p', { className: 'muted' }, `Khách chọn mã khi đặt hàng, mỗi đơn một mã, không dùng chung với quà đổi điểm và ưu đãi đơn đầu tiên. Mã áp dụng cả cho món đang giảm giá, nên tính lãi trước khi đặt mức giảm.${thanks.given ? ` Quà cảm ơn mua lại: đã tặng ${thanks.given}, đã dùng ${thanks.used}.` : ''}${care.given ? ` Voucher tặng riêng khách thân thiết: đã tặng ${care.given}, đã dùng ${care.used}.` : ''}${wheel.on || wheel.given ? ` Vòng quay: đã quay ${wheel.given}, đã dùng ${wheel.used}, tháng này đã tặng ${money(wheel.spent)} trong mức ${money(wheel.budget)}${wheel.on && !wheel.open ? '. Đã hết mức chi nên vòng quay đang tự ẩn tới tháng sau' : ''}.` : ''}`),
            button('Thêm mã giảm giá', () => couponDialog({ buyer_limit: 1, listed: true, active: true }, draw), 'primary')),
        table(['Mã', 'Giảm', 'Đơn tối thiểu', 'Đã dùng', 'Hết hạn', 'Trạng thái'], items.map((c) => ({ open: () => couponDialog(c, draw), cells: [h('td', {}, link(c.code, () => couponDialog(c, draw)), sub(c.name)), num(money(c.discount)), num(money(c.min_goods)),
            num(c.total_limit ? `${c.used} / ${c.total_limit}` : c.used), c.ends_on ? day(c.ends_on) : 'Chưa định', h('td', {}, tag(...COUPON_STATES[c.state]), sub(c.listed ? 'Mọi khách thấy' : 'Phải gõ mã'))] })), 'Chưa có mã giảm giá nào.'));
    draw(await api('GET', '/store/coupons'));
}

function couponDialog(c, draw) {
    const dlg = dialog(c.id ? `Mã ${c.code}` : 'Thêm mã giảm giá');
    const done = (res, text) => { dlg.close(); draw(res); toast(text); };
    const box = form([h('div', { className: 'grid' }, field('Mã', 'code', c.code, { required: true, maxLength: 20, placeholder: 'TET2027', hint: 'Chữ không dấu và số, khách gõ chữ thường cũng được' }),
        field('Tên', 'name', c.name, { required: true, maxLength: 100, placeholder: 'Mừng Tết', hint: 'Khách thấy tên này' }),
        field('Số tiền giảm (đồng)', 'discount', c.discount, { type: 'number', required: true, min: 1000 }),
        field('Đơn tối thiểu (đồng)', 'min_goods', c.min_goods, { type: 'number', required: true, min: 1001, hint: 'Tiền hàng chưa gồm phí giao, phải lớn hơn số tiền giảm' }),
        field('Dùng đến hết ngày', 'ends_on', c.ends_on, { type: 'date', hint: 'Bỏ trống là chưa định ngày' }),
        field('Tổng số lượt', 'total_limit', c.total_limit, { type: 'number', min: 1, hint: 'Cho mọi khách cộng lại. Bỏ trống là không giới hạn' }),
        field('Số lượt mỗi khách', 'buyer_limit', c.buyer_limit, { type: 'number', required: true, min: 1, hint: 'Đơn hủy thì khách được trả lại lượt' })),
        checkbox('Hiện cho mọi khách', 'listed', c.listed, 'Khách thấy mã ở trang chủ và khi đặt hàng. Bỏ tích thì chỉ ai có mã mới gõ vào được, dùng cho livestream hoặc gửi riêng khách cũ.'),
        checkbox('Đang dùng', 'active', c.active, 'Bỏ tích để tạm dừng mã.')], 'Lưu mã giảm giá', async (data) => {
        const res = await api(c.id ? 'PUT' : 'POST', `/store/coupons${c.id ? `/${c.id}` : ''}`, data);
        delete box.dataset.dirty;
        done(res, 'Đã lưu mã giảm giá');
    }, c.id ? [button('Xóa', async () => {
        if (await ask(`Xóa mã ${c.code}?`, 'Khách không dùng được mã này nữa. Đơn đã dùng mã giữ nguyên. Muốn dừng tạm thì bỏ tích Đang dùng.', 'Xóa', true)) done(await api('DELETE', `/store/coupons/${c.id}`), 'Đã xóa mã giảm giá');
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

/** Logo đang dùng, đặt trên nền xanh như đầu trang chủ Mini App. */
function logoImage(src) {
    const box = h('div', { className: 'logo-image' }, h('img', { src, alt: 'Logo cửa hàng', onerror: () => box.replaceWith(h('p', { className: 'notice error' }, 'Logo không tải được. Kiểm tra link và quyền chia sẻ trên Drive.')) }));
    return box;
}

/**
 * Các khu vực giao hàng: tên, phí và những tỉnh thành thuộc khu vực. Mỗi tỉnh thành chỉ nằm ở một khu vực.
 * regions: { miền: [[mã, tên]] }. Ô trong này không đặt name để form không gom lẫn, lấy dữ liệu bằng read().
 */
function zoneEditor(zones, regions) {
    const rows = [];
    const list = h('div');
    const node = h('div', {}, zones.some((z) => !z.provinces?.length) && h('p', { className: 'notice' }, 'Các khu vực đang có chưa chọn tỉnh thành nên khách vẫn phải tự chọn khu vực. Chọn tỉnh thành cho từng khu vực rồi lưu để phí giao tự tính.'),
        list, h('div', { className: 'bar gap' }, button('Thêm khu vực', () => { add({ name: '', fee: '', provinces: [] }, true).name.focus(); changed(); })));
    const changed = () => { refresh(); node.dispatchEvent(new Event('input', { bubbles: true })); };

    function refresh() {
        for (const row of rows) {
            for (const c of row.checks) c.disabled = !c.checked && rows.some((r) => r !== row && r.checks.some((x) => x.checked && x.value === c.value));
            const names = row.checks.filter((c) => c.checked).map((c) => c.title);
            row.summary.textContent = names.length ? `${names.length} tỉnh thành: ${names.join(', ')}` : 'Chưa chọn tỉnh thành, bấm để chọn';
        }
    }

    function add(z, open = false) {
        const row = { checks: [], summary: h('summary') };
        const groups = Object.entries(regions).map(([region, provinces]) => {
            const checks = provinces.map(([code, name]) => h('input', { type: 'checkbox', value: code, title: name, checked: !!z.provinces?.includes(code), onchange: refresh }));
            row.checks.push(...checks);
            return h('fieldset', {}, h('legend', {}, region, ' ', link('Chọn hết', () => {
                const free = checks.filter((c) => !c.disabled);
                const on = free.some((c) => !c.checked);
                free.forEach((c) => { c.checked = on; });
                changed();
            })), checks.map((c) => h('label', { className: 'check' }, c, h('span', {}, c.title))));
        });
        const name = field('Tên khu vực', '', z.name, { maxLength: 60, placeholder: 'Miền Nam', hint: 'Khách thấy cạnh phí giao' });
        const fee = field('Phí giao (đồng)', '', z.fee, { type: 'number', min: 0, max: 10000000, placeholder: '40000' });
        row.name = name.querySelector('input');
        row.fee = fee.querySelector('input');
        row.node = h('div', { className: 'zone' }, h('div', { className: 'grid' }, name, fee), h('details', { open }, row.summary, h('div', { className: 'provinces' }, groups)),
            link('Xóa khu vực này', () => { rows.splice(rows.indexOf(row), 1); row.node.remove(); changed(); }));
        rows.push(row);
        list.append(row.node);
        return row;
    }

    zones.forEach((z) => add(z, !z.provinces?.length));
    refresh();
    const stop = (text, input) => { throw Object.assign(new Error(text), { input }); };
    return { node, read: () => rows.map((row) => {
        const name = row.name.value.trim();
        const provinces = row.checks.filter((c) => c.checked).map((c) => c.value);
        if (!name) stop('Điền tên khu vực giao hàng, hoặc bấm Xóa khu vực này.', row.name);
        if (row.fee.value === '') stop(`Điền phí giao của khu vực ${name}. Miễn phí thì điền 0.`, row.fee);
        if (!provinces.length) stop(`Chọn tỉnh thành cho khu vực ${name}, hoặc bấm Xóa khu vực này.`, row.summary);
        return { name, fee: Number(row.fee.value), provinces };
    }) };
}

/** Các giải của vòng quay. Dòng để trống cả ba ô thì bỏ qua. */
function prizeEditor(prizes) {
    const total = h('p', { className: 'muted' });
    const rows = Array.from({ length: 6 }, (_, i) => {
        const p = prizes[i] ?? {};
        const row = [field(`Giải ${i + 1}: giảm (đồng)`, '', p.discount, { type: 'number', min: 1000, placeholder: i ? '' : '10000' }), field('Đơn tối thiểu (đồng)', '', p.min_goods, { type: 'number', min: 1001, placeholder: i ? '' : '100000' }),
            field('Tỉ lệ trúng (%)', '', p.rate, { type: 'number', min: 1, max: 99, placeholder: i ? '' : '60' })];
        return { node: h('div', { className: 'grid' }, row), inputs: row.map((f) => f.querySelector('input')) };
    });
    const count = () => {
        const sum = rows.reduce((n, r) => n + Number(r.inputs[2].value), 0);
        total.textContent = `Tổng tỉ lệ: ${sum}%. ${sum === 100 ? 'Đã đủ.' : 'Phải đúng 100% mới bật được.'}`;
    };
    const node = h('div', { oninput: count }, rows.map((r) => r.node), total);
    count();
    return { node, read: () => rows.filter((r) => r.inputs.some((i) => i.value !== '')).map(({ inputs }) => {
        const blank = inputs.find((i) => i.value === '');
        if (blank) throw Object.assign(new Error('Giải vòng quay cần đủ ba ô: số tiền giảm, đơn tối thiểu, tỉ lệ trúng. Không dùng giải đó thì xóa trống cả ba.'), { input: blank });
        const [discount, min_goods, rate] = inputs.map((i) => Number(i.value));
        return { discount, min_goods, rate };
    }) };
}

function storeSettingsForm(c, reload) {
    const prizes = prizeEditor(c.wheel_prizes);
    const secret = (label, name, hint) => field(label, name, '', { type: 'password', autocomplete: 'off', placeholder: c[`has_${name}`] ? 'Đã lưu, bỏ trống để giữ' : '', hint });
    const zones = zoneEditor(c.shipping_zones, c.provinces);
    const zaloResult = h('div');
    const box = form(clean([
        parts('store', [
            ['chung', 'Chung', [
                checkbox('Mở cửa hàng', 'enabled', c.enabled, 'Tắt thì người mua không xem và đặt hàng được, đơn cũ vẫn xem được.'),
                h('div', { className: 'grid' }, field('Tên cửa hàng', 'name', c.name, { maxLength: 100 }), field('Số điện thoại', 'phone', c.phone, { inputMode: 'tel', hint: 'Người mua bấm để gọi' }),
                    field('Link logo', 'logo', c.logo, { maxLength: 500, hint: 'Hiện cạnh tên cửa hàng trên Mini App. Dùng ảnh vuông, nền trong suốt hoặc trắng. File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết. Bỏ trống thì dùng logo có sẵn trong app' })),
                c.logo_preview && logoImage(c.logo_preview),
                h('h3', {}, 'Tồn kho'),
                h('div', { className: 'grid' }, field('Báo sắp hết khi còn', 'low_stock', c.low_stock, { type: 'number', min: 0, hint: 'Hiện ở Tổng quan và tab Sản phẩm. Từ 10 trở xuống thì khách cũng thấy "Chỉ còn" ở trang sản phẩm. 0 là không báo khách' }),
                    field('Tự hủy đơn chờ chuyển khoản sau (giờ)', 'hold_hours', c.hold_hours || '', { type: 'number', min: 0, max: 720, hint: 'Đơn chưa xác nhận, chưa có tiền thì hủy và trả hàng về kho. Nối SePay mà khách chuyển sai số tiền thì không hủy, chờ bạn xử lý. Ví dụ 48. Bỏ trống là không tự hủy' }))]],
            ['giao-hang', 'Giao hàng', [
                h('div', { className: 'grid' }, field('Phí giao hàng (đồng)', 'shipping_fee', c.shipping_fee, { type: 'number', min: 0, step: 1000, hint: 'Cho đơn không thuộc khu vực nào bên dưới' }),
                    field('Miễn phí giao từ (đồng)', 'free_ship_from', c.free_ship_from || '', { type: 'number', min: 0, step: 1000, hint: 'Tính trên tiền hàng sau khi trừ voucher. Bỏ trống là luôn tính phí' })),
                h('h3', {}, 'Phí giao theo tỉnh thành'),
                h('p', { className: 'muted' }, 'Gom các tỉnh thành cùng mức phí vào một khu vực. Khách chọn tỉnh thành là Mini App tự tính phí. Tỉnh thành không nằm trong khu vực nào tính theo Phí giao hàng ở trên. Không có khu vực nào là một mức cho mọi nơi.'),
                zones.node]],
            ['uu-dai', 'Ưu đãi', [
                h('h3', {}, 'Ưu đãi đơn đầu tiên'),
                h('p', { className: 'muted' }, 'Tự trừ vào đơn đầu tiên của mỗi tài khoản Zalo, khách không cần nhập mã. Mini App giới thiệu ưu đãi này ở trang chủ và giỏ hàng. Đơn hủy trước khi giao thì khách vẫn còn ưu đãi.'),
                h('div', { className: 'grid' }, field('Giảm cho đơn đầu tiên (đồng)', 'first_discount', c.first_discount || '', { type: 'number', min: 0, step: 1000, hint: 'Ví dụ 20000. Bỏ trống là tắt ưu đãi' }),
                    field('Đơn tối thiểu (đồng)', 'first_min', c.first_min || '', { type: 'number', min: 0, step: 1000, hint: 'Tiền hàng chưa gồm phí giao, phải lớn hơn số tiền giảm. Ví dụ 150000' })),
                h('h3', {}, 'Quà cảm ơn mua lại'),
                h('p', { className: 'muted' }, 'Đơn chuyển sang Đã giao thì khách được tặng một mã giảm giá riêng cho đơn sau. Khách trả hàng thì mã chưa dùng bị thu lại.'),
                h('div', { className: 'grid' }, field('Giảm cho đơn sau (đồng)', 'thanks_discount', c.thanks_discount || '', { type: 'number', min: 0, step: 1000, hint: 'Ví dụ 15000. Bỏ trống là không tặng' }),
                    field('Đơn sau tối thiểu (đồng)', 'thanks_min', c.thanks_min || '', { type: 'number', min: 0, step: 1000, hint: 'Phải lớn hơn số tiền giảm. Ví dụ 150000' }),
                    field('Dùng trong (ngày)', 'thanks_days', c.thanks_days, { type: 'number', min: 1, max: 365, hint: 'Tính từ ngày giao xong' }))]],
            ['vong-quay', 'Vòng quay', [
                h('h3', {}, 'Vòng quay trúng mã giảm giá'),
                h('p', { className: 'notice' }, 'Quay trúng thưởng có thể thuộc loại khuyến mại may rủi, phải đăng ký trước với Sở Công Thương, hoặc Bộ Công Thương khi bán ở nhiều tỉnh. Hỏi Sở Công Thương rồi hãy bật.'),
                h('p', { className: 'muted' }, 'Mỗi đơn đã giao được quay một lượt trong 14 ngày, lượt nào cũng trúng mã giảm giá cho đơn sau. Khi vòng quay đang mở thì mã trúng thay cho quà cảm ơn mua lại. Khách thấy rõ tỉ lệ từng giải.'),
                checkbox('Mở vòng quay', 'wheel_on', c.wheel_on, 'Bỏ tích là khách không thấy vòng quay. Mã khách đã trúng vẫn dùng được.'),
                prizes.node,
                h('div', { className: 'grid' }, field('Mức chi mỗi tháng (đồng)', 'wheel_budget', c.wheel_budget || '', { type: 'number', min: 0, step: 1000, hint: 'Tổng tiền giảm của các mã trúng trong tháng. Không còn đủ cho giải lớn nhất thì vòng quay tự ẩn. Ví dụ 1000000' }),
                    field('Mã dùng trong (ngày)', 'wheel_days', c.wheel_days, { type: 'number', min: 1, max: 365, hint: 'Tính từ ngày quay' }))]],
            ['diem', 'Điểm, hạng', [
                h('div', { className: 'grid' }, field('Số tiền được 1 điểm (đồng)', 'point_spend', c.point_spend, { type: 'number', min: 0, hint: 'Ví dụ 10000: mua 150.000đ được 15 điểm. 0 là không tích điểm. Chỉ áp dụng cho đơn mới' })),
                h('h3', {}, 'Giới thiệu bạn bè'),
                h('p', { className: 'muted' }, 'Khách đã nhận ít nhất một đơn thì có link giới thiệu. Bạn của khách mở link, đặt đơn đầu tiên, nhận hàng và trả tiền xong thì cả hai được cộng điểm. Cùng tài khoản Zalo hoặc cùng số điện thoại thì không tính. Điểm chỉ có ích khi đã có quà ở tab Quà đổi điểm.'),
                h('div', { className: 'grid' }, field('Điểm cho mỗi người', 'referral_points', c.referral_points || '', { type: 'number', min: 0, hint: 'Ví dụ 20. Bỏ trống là tắt' }),
                    field('Đơn đầu của bạn tối thiểu (đồng)', 'referral_min', c.referral_min || '', { type: 'number', min: 0, step: 1000, hint: 'Tiền hàng trước khi giảm. Bỏ trống là đơn nào cũng được' })),
                h('h3', {}, 'Hạng thành viên'),
                h('p', { className: 'muted' }, 'Tính theo tiền hàng của các đơn đã giao và đã thu tiền, từ trước tới nay. Lên hạng thì các đơn sau được cộng thêm điểm. Cần bật Số tiền được 1 điểm ở trên.'),
                h('div', { className: 'grid' }, field('Hạng Bạc từ (đồng)', 'silver_from', c.silver_from || '', { type: 'number', min: 0, step: 1000, hint: 'Ví dụ 1000000. Bỏ trống cả hai ô là không có hạng này' }),
                    field('Hạng Bạc cộng thêm (% điểm)', 'silver_bonus', c.silver_bonus || '', { type: 'number', min: 0, max: 1000, hint: 'Ví dụ 20: đơn được 10 điểm thì thành 12' }),
                    field('Hạng Vàng từ (đồng)', 'gold_from', c.gold_from || '', { type: 'number', min: 0, step: 1000, hint: 'Ví dụ 3000000' }),
                    field('Hạng Vàng cộng thêm (% điểm)', 'gold_bonus', c.gold_bonus || '', { type: 'number', min: 0, max: 1000, hint: 'Ví dụ 50. Phải cao hơn hạng Bạc' }))]],
            ['nhan-tien', 'Nhận tiền', [
                h('h3', {}, 'Tài khoản nhận chuyển khoản'),
                h('p', { className: 'muted' }, 'Riêng cho bán lẻ, khác tài khoản thu tiền gia hạn ở mục Doanh thu. Nhân viên kiểm tra tiền về rồi bấm Đã nhận tiền trong đơn, hoặc để SePay tự xác nhận.'),
                h('div', { className: 'grid' }, field('Ngân hàng', 'bank_bin', c.bank_bin, { options: [['', 'Chọn ngân hàng'], ...Object.entries(c.banks)] }),
                    field('Số tài khoản', 'account_no', c.account_no, { inputMode: 'numeric', pattern: '[0-9]{4,20}' }), field('Tên chủ tài khoản', 'account_name', c.account_name, { maxLength: 60, hint: 'Viết không dấu như trên thẻ' })),
                checkbox('Tự xác nhận khi tiền về, qua SePay', 'auto_confirm', c.auto_confirm, 'Tiền vào đúng số tiền và có mã đơn DH thì đơn tự chuyển thành Đã thu tiền. Khoản không khớp thì báo ở Tổng quan và Telegram, xử lý ở Doanh thu, tab Chuyển khoản.'),
                h('details', {}, h('summary', {}, 'Cách nối SePay'), h('ol', { className: 'steps' }, h('li', {}, 'Trên my.sepay.vn, thêm tài khoản ngân hàng ở trên.'),
                    h('li', {}, 'Mục Cấu trúc mã thanh toán: thêm tiền tố ', h('code', {}, 'DH'), ', hậu tố là số, độ dài từ 1 đến 15 ký tự.'),
                    h('li', {}, 'Mục Webhooks, sự kiện Có tiền vào, chọn cả tài khoản này. Địa chỉ ', h('code', {}, c.webhook_url), ', xác thực API Key, khóa ', h('code', {}, c.webhook_key || 'hiện sau khi tích ô trên và lưu'), '. Đã nối cho phần gia hạn thì dùng chung webhook đó.'),
                    h('li', {}, 'Đặt một đơn nhỏ rồi chuyển khoản thử trước khi dùng thật.')))]],
            ['bao-tin', 'Báo tin', [
                h('h3', {}, 'Báo đơn mới qua Telegram'),
                h('p', { className: 'muted' }, 'Tin gồm mã đơn, sản phẩm và số tiền, không có tên và số điện thoại khách. Trong Telegram tìm @BotFather, gửi /newbot để lấy Bot token, rồi mở bot vừa tạo bấm Start. Muốn báo vào nhóm thì thêm bot vào nhóm.'),
                h('div', { className: 'grid' }, secret('Bot token', 'telegram_token'), field('Chat ID', 'telegram_chat', c.telegram_chat, { hint: 'Bỏ trống rồi bấm Kiểm tra Telegram để tự tìm. Xóa ô này là thôi báo' })),
                c.has_telegram_token && h('div', { className: 'bar gap' }, button('Kiểm tra Telegram', async () => {
                    const r = await api('POST', '/store/telegram');
                    box.elements.telegram_chat.value = r.telegram_chat;
                    toast('Đã gửi tin thử, mở Telegram để xem');
                })),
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
            ['ket-noi', 'Kết nối', [
                h('h3', {}, 'Website bán hàng'),
                h('p', { className: 'muted' }, 'Để website gọi được máy chủ này và khách đăng nhập được bằng Google. Chưa có Client ID thì khách vẫn mua được không cần tài khoản.'),
                h('ol', { className: 'steps' }, h('li', {}, 'Vào console.cloud.google.com, mục APIs & Services, Credentials, tạo OAuth client ID loại Web application.'),
                    h('li', {}, 'Ô Authorized JavaScript origins dán đúng địa chỉ website điền dưới đây.'), h('li', {}, 'Chép Client ID về đây. Không cần Client Secret.')),
                h('div', { className: 'grid' }, field('Địa chỉ website', 'web_url', c.web_url, { placeholder: 'https://tramoctam.vn', maxLength: 200, hint: 'Chỉ gồm https và tên miền. Có www hay không phải đúng như địa chỉ khách thấy' }), field('Client ID của Google', 'google_client_id', c.google_client_id, { maxLength: 200, autocomplete: 'off' })),
                h('p', { className: 'muted' }, 'Logo, tên, màu và các phần ẩn hiện của website: xem tab Website.'),
                h('h3', {}, 'Nối Zalo'),
                h('ol', { className: 'steps' },
                    h('li', {}, 'Trong trang quản lý Mini App, mở Checkout SDK, thêm hai cách thanh toán: COD và Chuyển khoản ngân hàng (điền đúng tài khoản ở phần Nhận tiền).'),
                    h('li', {}, 'Ô Notify URL của cả hai dán địa chỉ ', h('code', {}, c.notify_url), '.'), h('li', {}, 'Chép các khóa về đây.')),
                h('div', { className: 'grid' }, field('Mini App ID', 'app_id', c.app_id, { inputMode: 'numeric' }), secret('App Secret', 'app_secret', 'Của Zalo App, ở developers.zalo.me'), secret('Private Key', 'private_key', 'Ở cấu hình chung của Checkout SDK')),
                checkbox('Chạy thử thanh toán', 'sandbox', c.sandbox, 'Dùng COD_SANDBOX và BANK_SANDBOX, chỉ người phát triển Mini App thấy. Bán thật thì bỏ tích.')]],
        ])]), 'Lưu cài đặt cửa hàng', async (data) => {
        await api('PUT', '/store/settings', { ...data, shipping_zones: zones.read(), wheel_prizes: prizes.read() });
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
 * Các ô bán lẻ: giá, khuyến mãi, tồn kho, phân loại (combo), danh mục. Dùng ở tab Bán lẻ, cửa sổ ở trang Bán lẻ và form thêm sản phẩm.
 * Tên ô có chữ retail_ để không lẫn với giá, kho gợi ý đăng Shopee trong cùng form.
 */
function retailFields(p, categories, plants) {
    const name = field('Tên danh mục mới', 'retail_category_name', '', { required: true, maxLength: 40, placeholder: 'Bánh kẹo', hint: 'Đứng cuối menu, đổi thứ tự ở Bán lẻ, tab Danh mục' });
    const input = name.querySelector('input');
    const pick = (value) => { name.hidden = input.disabled = value !== 'new'; if (value === 'new') input.focus(); };
    // Chưa bán lẻ thì chọn sẵn danh mục trùng tên dòng sản phẩm
    const current = (p.retail ? p.retail.category_id : categories.find((c) => c.name === p.product_line)?.id) ?? '';
    pick(current);
    const single = [field('Giá bán lẻ (đồng)', 'retail_price', p.retail?.price, { type: 'number', min: 1000, hint: 'Bỏ trống là không bán lẻ' }),
        field('Tồn kho', 'retail_stock', p.retail?.stock, { type: 'number', min: 0, hint: 'Tự trừ khi có đơn, tự cộng khi hủy đơn' }),
        field('Giá khuyến mãi (đồng)', 'retail_sale', p.retail?.on_sale ? p.retail.sale_price : '', { type: 'number', min: 1000, hint: 'Khách thấy giá này kèm giá gốc gạch ngang. Bỏ trống là không giảm' })];
    const kinds = variantFields(p.retail);
    const split = checkbox('Bán theo phân loại, combo', 'retail_split', Boolean(p.retail?.variants.length), 'Ví dụ 1 hộp, 2 hộp, 3 hộp. Khách chọn loại khi mua, mỗi loại một giá và tồn kho riêng');
    const box = split.querySelector('input');
    const choose = () => {
        for (const el of [kinds, ...single]) el.hidden = (el === kinds) !== box.checked;
        for (const el of [...single.map((f) => f.querySelector('input')), kinds]) el.disabled = el.closest('[hidden]') !== null;
        if (box.checked) kinds.start(single.map((f) => f.querySelector('input').value));
    };
    box.addEventListener('change', choose);
    choose();
    return h('div', {}, split, kinds, h('div', { className: 'grid' }, single,
        field('Giảm đến hết ngày', 'retail_sale_until', p.retail?.on_sale ? p.retail.sale_until : '', { type: 'date', hint: 'Bỏ trống là giảm tới khi bạn xóa giá khuyến mãi' }),
        field('Danh mục trên Mini App', 'retail_category', current, { options: [['', 'Chưa xếp'], ...categories.map((c) => [c.id, c.name]), ['new', '+ Thêm danh mục mới']],
            onchange: (e) => pick(e.target.value), hint: 'Chưa xếp thì Mini App để ở mục Khác' }), name), plantFields(p.retail?.article_ids ?? [], plants));
}

/** Bài Cỏ cây để gắn vào sản phẩm. */
const plantArticles = async () => (can('catalog') ? (await api('GET', '/store/articles/plants')).items : []);

/** Chọn bài cho mục Thảo mộc của trang sản phẩm. Bài đang chọn đứng đầu theo thứ tự khách thấy, tích thêm thì nối vào sau. */
function plantFields(chosen, plants) {
    const picked = new Set(chosen.filter((id) => plants.some((a) => a.id === id)));
    const order = h('small', { ariaLive: 'polite' });
    const nameOf = (a) => a.plant || a.title;
    const say = () => { order.textContent = picked.size ? `Khách thấy theo thứ tự: ${[...picked].map((id) => nameOf(plants.find((a) => a.id === id))).join(', ')}.` : 'Chưa chọn bài nào thì Mini App ẩn mục này.'; };
    const row = (a) => {
        const box = checkbox(nameOf(a), '', picked.has(a.id), [a.plant && a.title, !a.active && 'Bản nháp, khách chưa thấy'].filter(Boolean).join('. '));
        box.querySelector('input').addEventListener('change', (e) => { e.target.checked ? picked.add(a.id) : picked.delete(a.id); say(); });
        return box;
    };
    const sorted = [...[...picked].map((id) => plants.find((a) => a.id === id)), ...plants.filter((a) => !picked.has(a.id))];
    const out = h('fieldset', { className: 'plants' }, h('legend', {}, 'Thảo mộc trong sản phẩm'),
        h('p', { className: 'muted' }, 'Tích các bài giới thiệu từng loại cây có trong sản phẩm, khách đọc ngay ở trang sản phẩm. Chỉ gắn bài nói về hình dáng, nơi mọc, mùi vị, cách pha. Đừng gắn bài có công dụng chữa bệnh: đặt cạnh nút mua là quảng cáo thực phẩm như thuốc.'),
        plants.length ? [h('div', { className: 'plant-list' }, sorted.map(row)), order] : h('p', { className: 'notice' }, 'Chưa có bài nào ở mục Cỏ cây. Viết bài ở Bán lẻ, tab Tin tức, rồi quay lại đây để chọn.'));
    out.picked = () => [...picked];
    say();
    return out;
}

const MAX_VARIANTS = 20;

/** Danh sách phân loại, mỗi loại một dòng. start(giá, kho, khuyến mãi): mở lần đầu thì điền dòng đầu bằng số đang bán. */
function variantFields(r) {
    const rows = h('div');
    const box = h('fieldset', { className: 'variants' });
    const changed = () => { box.closest('form').dataset.dirty = '1'; draw(); };
    const small = (text, label, run) => h('button', { type: 'button', ariaLabel: label, onclick: () => { run(); changed(); } }, text);
    const add = (v = {}) => {
        const cell = (label, key, value, opts) => { const f = field(label, '', value, opts); f.querySelector('input').dataset.key = key; return f; };
        const number = { type: 'number', min: 1000 };
        const row = h('div', { className: 'variant' }, cell('Tên loại', 'name', v.name, { required: true, maxLength: 40, placeholder: `${rows.children.length + 1} Hộp` }),
            cell('Giá bán (đồng)', 'price', v.price, { ...number, required: true }), cell('Giá khuyến mãi', 'sale_price', r?.on_sale ? v.sale_price : '', number),
            cell('Tồn kho', 'stock', v.stock, { type: 'number', min: 0, required: true }),
            h('div', { className: 'bar' }, small('Lên', 'Đưa loại này lên trên', () => row.previousElementSibling?.before(row)), small('Xóa', 'Xóa loại này', () => row.remove())));
        if (v.id) Object.assign(row.dataset, { id: v.id, was: v.stock });
        rows.append(row);
        return row;
    };
    const more = h('button', { type: 'button', onclick: () => { const row = add(); changed(); row.querySelector('input').focus(); } }, 'Thêm phân loại');
    const draw = () => {
        [...rows.children].forEach((row, i, all) => { const [up, remove] = row.querySelectorAll('button'); up.disabled = i === 0; remove.disabled = all.length === 1; });
        more.hidden = rows.children.length >= MAX_VARIANTS;
    };
    r?.variants.forEach(add);
    box.append(field('Tên nhóm phân loại', 'retail_variant_name', r?.variant_name || 'Combo', { maxLength: 30, hint: 'Khách thấy tên này phía trên các lựa chọn' }), rows, more);
    box.start = ([price, stock, sale]) => {
        if (!rows.children.length) { const row = add({ price, stock }); row.querySelector('[data-key=sale_price]').value = sale; }
        draw();
    };
    return box;
}

/** Đọc các dòng phân loại đang mở. stop: báo lỗi và đưa con trỏ về ô sai. */
function takeVariants(stop) {
    const names = new Set();
    return [...document.querySelectorAll('dialog[open] .variant')].map((row) => {
        const input = (key) => row.querySelector(`[data-key=${key}]`);
        const number = (key) => (input(key).value === '' ? null : Number(input(key).value));
        const name = input('name').value.trim();
        if (!name) stop('Điền tên loại, ví dụ 2 Hộp.', input('name'));
        if (names.has(name.toLowerCase())) stop(`Có hai loại cùng tên ${name}. Đặt tên khác nhau.`, input('name'));
        names.add(name.toLowerCase());
        const [price, sale_price] = [number('price'), number('sale_price')];
        if (sale_price && sale_price >= price) stop(`Giá khuyến mãi của ${name} phải thấp hơn giá bán.`, input('sale_price'));
        return { id: row.dataset.id ? Number(row.dataset.id) : null, name, price, sale_price, stock: number('stock'), stock_was: row.dataset.id ? Number(row.dataset.was) : null };
    });
}

/** Lấy các ô bán lẻ ra khỏi data của form, tạo danh mục mới nếu cần. Trả dữ liệu cho API retail. */
async function takeRetail(data, creating = false) {
    const { retail_price: price, retail_stock: stock, retail_category: category, retail_category_name: name, retail_sale: sale, retail_sale_until: until, retail_split: split, retail_variant_name: group } = data;
    for (const key of Object.keys(data)) if (key.startsWith('retail_')) delete data[key];
    const stop = (text, input) => { throw Object.assign(new Error(text), { input: typeof input === 'string' ? document.querySelector(`dialog[open] [name=${input}]`) : input }); };
    const variants = split ? takeVariants(stop) : [];
    if (split) {
        if (until && !variants.some((v) => v.sale_price)) stop('Điền giá khuyến mãi cho ít nhất một loại, hoặc bỏ trống ngày.', 'retail_sale_until');
    } else {
        if (price && !stock) stop('Điền tồn kho để bán lẻ sản phẩm này. Hết hàng thì điền 0.', 'retail_stock');
        if (sale && !price) stop('Điền giá bán lẻ trước rồi mới đặt được giá khuyến mãi.', 'retail_price');
        if (sale && Number(sale) >= Number(price)) stop('Giá khuyến mãi phải thấp hơn giá bán lẻ.', 'retail_sale');
        if (until && !sale) stop('Điền giá khuyến mãi, hoặc bỏ trống ngày.', 'retail_sale');
        if (!price && (category === 'new' || (creating && category))) stop('Điền giá bán lẻ thì sản phẩm mới vào được danh mục trên Mini App.', 'retail_price');
    }
    let id = category && Number(category);
    if (category === 'new') {
        const wanted = name.trim().toLowerCase();
        const find = (items) => items.find((c) => c.name.toLowerCase() === wanted)?.id;
        const { items } = await api('GET', '/store/categories');
        id = find(items);       // có sẵn tên này, kể cả vừa tạo ở lần bấm lưu bị lỗi trước đó, thì dùng luôn
        id ??= find((await api('POST', '/store/categories', { name, position: items.reduce((top, c) => Math.max(top, c.position), 0) + 1 })).items);
    }
    const article_ids = document.querySelector('dialog[open] .plants').picked();
    if (split) return { variant_name: group, variants, category_id: id, sale_until: until, article_ids };
    return { article_ids, price: price && Number(price), stock: stock && Number(stock), category_id: id, sale_price: sale && Number(sale), sale_until: until, variants };
}

/** Tab Bán lẻ trong cửa sổ sản phẩm của Kho hàng, và cửa sổ ở tab Sản phẩm của trang Bán lẻ. */
const retailForm = (p, categories, plants, refresh, extra = []) => form([h('p', { className: 'muted' }, 'Giá và tồn kho trên Zalo Mini App, tách khỏi giá gợi ý đăng Shopee. Mini App dùng tên và mô tả của bộ 1 trong đợt đang dùng.'),
    retailFields(p, categories, plants)], 'Lưu giá bán lẻ', async (data) => {
    const retail = await takeRetail(data);
    const selling = retail.price || retail.variants.length;
    if (p.retail && !p.retail.variants.length) retail.stock_was = p.retail.stock;     // đơn đặt trong lúc đang sửa vẫn được trừ đúng
    await api('PUT', `/products/${p.id}/retail`, retail);
    toast(selling ? 'Đã lưu giá bán lẻ' : 'Đã thôi bán lẻ sản phẩm này');
    await refresh();
}, extra);
