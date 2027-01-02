'use strict';
// Kho hàng: sản phẩm và đợt nội dung.

const productFilter = { q: '', status: '' };

function productState(p) {
    return { hidden: tag('Đang ẩn'), missing: tag('Cần bổ sung', 'warn'), ready: tag('Đăng được', 'ok'), retail: tag('Chỉ bán lẻ') }[p.state];
}

const showProducts = (main) => listPage(main, {
    title: 'Sản phẩm', path: '/products', filter: productFilter, search: 'Tìm tên, mã sản phẩm, SKU',
    actions: (reload) => button('Thêm sản phẩm', () => productDialog(null, reload), 'primary'),
    states: [['', 'Tất cả', 'total'], ['ready', 'Đăng được', 'ready'], ['missing', 'Cần bổ sung', 'missing'], ['retail', 'Chỉ bán lẻ', 'retail'], ['hidden', 'Đang ẩn', 'hidden']],
    heads: ['Sản phẩm', 'Đợt đang dùng', 'Bộ tên', 'Ảnh đại diện', 'Ảnh', 'Video', 'Đã đăng 30 ngày', 'Trạng thái'], empty: 'Kho chưa có sản phẩm nào. Bấm Thêm sản phẩm để tạo.',
    row: (p, reload) => ({ open: () => productDialog(p.id, reload), cells: [
        h('td', {}, link(p.name || p.id, () => productDialog(p.id, reload)), p.name && sub(p.id)), p.batch?.name || h('span', { className: 'muted' }, 'Chưa chọn'), num(p.contents_count),
        ...['covers', 'images', 'videos'].map((k) => num(p.media_counts[k])), num(p.posted_30d), h('td', {}, productState(p), ['missing', 'retail'].includes(p.state) && sub(p.problems[0]))] }),
});

/** retailOnly: tích sẵn Chỉ bán trên Mini App, khi thêm sản phẩm từ trang Bán lẻ. */
async function productDialog(id, reload, tab = '', retailOnly = false) {
    const [p, { items: batches }, { items: categories }, plants] = await Promise.all([id ? api('GET', `/products/${id}`) : { active: true, retail_only: retailOnly, problems: [], brand: 'Trà Mộc Tâm' }, api('GET', '/batches'), api('GET', '/store/categories'), plantArticles()]);
    const dlg = dialog(id ? (p.name || id) : 'Thêm sản phẩm', { tall: true, note: id ? `Mã ${id}` : 'Tạo xong mới thêm được tên, mô tả và ảnh.' });
    const refresh = async (newId = id, next = view.current) => { dlg.close(); await reload(); await productDialog(newId, reload, next); };
    const text = (label, name, opts) => field(label, name, p[name], opts);
    const grid = (...items) => h('div', { className: 'grid' }, items);
    const basic = h('div', {}, id && p.problems.length > 0 && h('div', { className: 'notice' }, h('strong', {}, p.retail_only ? 'Còn thiếu để bán trên Mini App' : 'Còn thiếu để khách đăng được'), h('ul', {}, p.problems.map((t) => h('li', {}, t)))),
        grid(!id && field('Mã sản phẩm', 'id', '', { required: true, maxLength: 100, pattern: '[A-Za-z0-9._\\-]+', placeholder: 'tra-hoa-cuc', hint: 'Chữ không dấu, không đổi được về sau' }),
            field('Dòng sản phẩm', 'product_line', p.product_line, { options: [['', 'App tự đoán'], ...settings.product_lines.map((l) => [l, l])] }),
            text('Trọng lượng', 'weight', { required: true, placeholder: '100 g' }), text('Kích thước hộp (cm)', 'size', { placeholder: '10 x 15 x 5', hint: 'Rộng x dài x cao' }),
            text('Giá (đồng)', 'price', { type: 'number', min: 0 }), text('Kho hàng', 'stock', { type: 'number', min: 0 }), text('SKU', 'sku'),
            id && field('Đợt đang dùng', 'batch_id', p.batch_id, { options: [['', 'Chưa chọn'], ...batches.map((b) => [b.id, b.name])] })),
        field('Thư mục Google Drive', 'drive_folder', p.drive_folder_id && `https://drive.google.com/drive/folders/${p.drive_folder_id}`, { placeholder: 'https://drive.google.com/drive/folders/...', hint: 'Bên trong có 3 thư mục con: anh-dai-dien, anh-san-pham, video' }),
        checkbox('Đang bán', 'active', p.active, 'Bỏ tích là ẩn khỏi cả App Shoppe và Mini App'),
        checkbox('Chỉ bán trên Mini App', 'retail_only', p.retail_only, 'Không gửi cho khách dùng App Shoppe để đăng Shopee'),
        !id && can('catalog') && h('div', {}, h('h3', {}, 'Bán trên Zalo Mini App'), h('p', { className: 'muted' }, 'Không bán lẻ thì bỏ trống. Sửa lại được ở tab Bán lẻ. Khách thấy sản phẩm sau khi có tên và mô tả.'), retailFields(p, categories), plantFields([], plants)));
    const detail = h('div', {}, grid(text('Thương hiệu', 'brand', { maxLength: 80 }), text('Xuất xứ', 'origin', { maxLength: 80, placeholder: 'Việt Nam' }), text('Hạn sử dụng', 'shelf_life', { placeholder: '12 tháng' }),
        text('Quy cách', 'pack_spec', { placeholder: '30 gói x 3 gam' }), text('Tổ chức sản xuất', 'maker_name', { maxLength: 80 }), text('Địa chỉ sản xuất', 'maker_address', { maxLength: 80 })),
    text('Thành phần', 'ingredients', { type: 'textarea' }),
    text('Ngành hàng trên Shopee', 'category', { placeholder: 'Thực phẩm và đồ uống > Đồ uống > Trà', hint: 'Bỏ trống thì app tự nhớ sau lần đăng đầu' }));
    const info = form([basic, detail], id ? 'Lưu thông tin' : 'Tạo sản phẩm', async (data) => {
        for (const k of ['price', 'stock']) data[k] = data[k] === null ? null : Number(data[k]);
        const retail = id || !can('catalog') ? null : await takeRetail(data, true);
        const saved = await api(id ? 'PATCH' : 'POST', id ? `/products/${id}` : '/products', data);
        let next = id ? view.current : 'noi-dung';
        toast(id ? 'Đã lưu thông tin' : 'Đã tạo sản phẩm');
        if (retail?.price || retail?.variants.length) {
            // Sản phẩm đã tạo rồi: lỗi ở bước này thì mở tab Bán lẻ để điền lại, không bắt tạo lại
            try { await api('PUT', `/products/${saved.id}/retail`, retail); } catch (err) { next = 'ban-le'; toast(`Đã tạo sản phẩm nhưng chưa lưu được giá bán lẻ. ${err.message}`, true); }
        }
        await refresh(saved.id, next);
    }, id && !settings.permissions ? [button('Xóa sản phẩm', async () => {
        if (!(await ask('Xóa sản phẩm này?', 'Mất cả tên, mô tả và danh sách ảnh, không lấy lại được. Muốn tạm ngừng thì bỏ tích Đang bán.', 'Xóa sản phẩm', true))) return;
        await api('DELETE', `/products/${id}`);
        dlg.close();
        toast('Đã xóa sản phẩm');
        await reload();
    }, 'danger')] : []);
    const posts = productPosts(id);
    const view = dlg.tabs([{ key: 'co-ban', label: 'Cơ bản', panel: info, part: basic }, { key: 'chi-tiet', label: 'Thông tin chi tiết', panel: info, part: detail },
        id && { key: 'noi-dung', label: 'Tên và mô tả', count: p.contents_count, panel: contentSection(p, batches, refresh, () => dlg.close()) },
        id && { key: 'anh', label: 'Ảnh và video', count: p.media_counts.covers + p.media_counts.images + p.media_counts.videos, panel: mediaSection(p, refresh) },
        id && can('catalog') && { key: 'ban-le', label: 'Bán lẻ', panel: retailForm(p, categories, plants, refresh) },
        id && !settings.permissions && { key: 'luot-dang', label: 'Lượt đăng', panel: posts.box, load: posts.load }], tab);
}

/** Tên và mô tả: chọn đợt, mỗi bộ là một tab. */
function contentSection(p, batches, refresh, close) {
    const box = track(h('div'));
    if (!batches.length) {
        box.append(h('div', { className: 'blank' }, h('p', {}, 'Chưa có đợt nội dung nào. Tạo một đợt rồi quay lại đây viết tên và mô tả.'),
            button('Mở Đợt nội dung', async () => { close(); await open('batches'); }, 'primary')));
        return box;
    }
    let rows = [];
    let shown;
    const area = h('div');
    const make = (c = {}) => h('div', {}, field('Tên sản phẩm', '', c.name, { className: 'c-name', hint: 'Tối đa 120 ký tự' }), field('Mô tả', '', c.description, { type: 'textarea', className: 'c-desc' }));
    const draw = (current) => {
        const t = tabs(rows.map((panel, i) => ({ key: String(i), label: `Bộ ${i + 1}`, panel })), String(current));
        t.bar.append(h('button', { type: 'button', className: 'add', onclick: () => { rows.push(make()); draw(rows.length - 1); } }, icon('plus'), 'Thêm bộ'));
        area.replaceChildren(h('div', { className: 'bar spread' }, h('div', { className: 'sub-tabs' }, t.bar),
            rows.length > 1 && button('Bỏ bộ này', async () => { const i = Number(t.current); rows.splice(i, 1); box.dataset.dirty = '1'; draw(Math.max(0, i - 1)); }, 'danger')), ...rows);
    };
    const load = (batch) => { shown = batch; rows = (p.contents[batch] || [{}]).map(make); draw(0); };
    const pick = field('Đợt', '', p.batch_id || batches[0].id, { options: batches.map((b) => [b.id, b.name + (b.id === p.batch_id ? ' (đang dùng)' : '')]), oninput: (e) => e.stopPropagation(), onchange: async (e) => {
        const next = e.target.value;
        if (box.dataset.dirty && !(await askDiscard())) { e.target.value = shown; return; }
        delete box.dataset.dirty;
        load(next);
    } });
    const select = pick.querySelector('select');
    load(select.value);
    box.append(h('div', { className: 'bar' }, pick, h('p', { className: 'muted' }, 'Gói chỉ dùng một tên sẽ nhận bộ 1. Gói dùng nhiều tên nhận tất cả, mỗi shop một bộ.')), area,
        h('div', { className: 'foot' }, h('div', { className: 'bar' }, h('span', { className: 'unsaved' }, 'Có thay đổi chưa lưu'), button('Lưu tên và mô tả', async () => {
            const contents = rows.map((el) => ({ name: el.querySelector('.c-name').value.trim(), description: el.querySelector('.c-desc').value.trim() })).filter((c) => c.name || c.description);
            await api('PUT', `/products/${p.id}/contents/${select.value}`, { contents });
            toast('Đã lưu tên và mô tả');
            await refresh();
        }, 'primary'))));
    return box;
}

function mediaSection(p, refresh) {
    const manual = (k) => p.media[k].filter((m) => m.source === 'manual').map((m) => m.url).join('\n');
    const areas = Object.fromEntries([['covers', 'Link ảnh đại diện'], ['images', 'Link ảnh sản phẩm'], ['videos', 'Link video MP4']]
        .map(([k, label]) => [k, field(label, '', manual(k), { type: 'textarea', hint: 'Mỗi dòng một link https' })]));
    const c = p.media_counts;
    const v = p.vip_counts;
    const drive = h('div', {}, p.drive_folder_id ? h('div', { className: 'option' }, h('div', {}, h('strong', {}, 'Thư mục Google Drive'), h('p', { className: 'muted' }, `Đọc lần gần nhất: ${time(p.drive_synced_at)}`)),
        button('Đọc lại thư mục', async () => {
            let r;
            try { r = await api('POST', `/products/${p.id}/drive`); } catch (err) { await refresh(); throw err; }
            toast(r.skipped.length ? `Đã đọc xong. Lưu ý: ${r.skipped.slice(0, 3).join('; ')}${r.skipped.length > 3 ? ` và ${r.skipped.length - 3} mục khác` : ''}` : 'Đã đọc xong thư mục');
            await refresh();
        }, 'primary')) : h('p', { className: 'muted' }, 'Muốn lấy tự động: điền thư mục Google Drive ở tab Cơ bản. Hoặc dán link từng file ở tab bên cạnh.'),
    table(['Loại', 'Kho thường', 'Cần', 'Thêm cho VIP'], [['Ảnh đại diện', num(c.covers), 'Ít nhất 1', num(v.covers)], ['Ảnh sản phẩm', num(c.images), 'Ít nhất 8', num(v.images)], ['Video', num(c.videos), 'Không bắt buộc', num(v.videos)]]),
    h('p', { className: 'muted' }, 'Kho thường: khách mọi gói nhận theo số ảnh của gói. Thêm cho VIP: đọc từ thư mục cùng tên trong thư mục VIP gốc, chỉ khách gói được nhận kho VIP tải được, qua máy chủ.'));
    const paste = track(h('div', {}, Object.values(areas), h('div', { className: 'foot' }, h('div', { className: 'bar' }, h('span', { className: 'unsaved' }, 'Có thay đổi chưa lưu'), button('Lưu link', async () => {
        const body = Object.fromEntries(Object.entries(areas).map(([k, el]) => [k, el.querySelector('textarea').value.split('\n').map((s) => s.trim()).filter(Boolean)]));
        await api('PUT', `/products/${p.id}/media`, body);
        toast('Đã lưu link');
        await refresh();
    }, 'primary')))));
    const t = tabs([{ key: 'kho', label: 'Đang có', panel: drive }, { key: 'link', label: 'Dán link từng file', panel: paste }], 'kho');
    return h('div', {}, h('div', { className: 'sub-tabs' }, t.bar), drive, paste);
}

// ------------------------------------------------------------------ đợt nội dung
async function showBatches(main) {
    const { items } = await api('GET', '/batches');
    const reload = () => showBatches(main);
    main.replaceChildren(pageHead('Đợt nội dung', 'Mỗi đợt là một lượt tên và mô tả mới. Viết nội dung trong từng sản phẩm, xong bấm Dùng đợt này. Khách bấm Đồng bộ kho là nhận được.',
        button('Thêm đợt', () => batchDialog(null, reload), 'primary')),
    table(['Đợt', 'Đã viết', 'Đang dùng', ''], items.map((b) => ({ open: () => batchDialog(b, reload), cells: [
        h('td', {}, link(b.name, () => batchDialog(b, reload)), sub(b.id)), num(`${b.products_written} sản phẩm`), num(`${b.products_using} sản phẩm`),
        h('td', { className: 'act' }, b.products_written > 0 && button('Dùng đợt này', async () => {
            if (!(await ask(`Dùng "${b.name}"?`, `${b.products_written} sản phẩm đã viết nội dung sẽ chuyển sang đợt này.`, 'Dùng đợt này'))) return;
            const r = await api('POST', `/batches/${encodeURIComponent(b.id)}/activate`);
            toast(`Đã chuyển ${r.products} sản phẩm`);
            await reload();
        }), !settings.permissions && button('Xóa', async () => {
            if (!(await ask(`Xóa "${b.name}"?`, 'Mất luôn tên, mô tả đã viết cho đợt này.', 'Xóa đợt', true))) return;
            await api('DELETE', `/batches/${encodeURIComponent(b.id)}`);
            toast('Đã xóa đợt');
            await reload();
        }, 'danger'))] })), 'Chưa có đợt nào. Bấm Thêm đợt để tạo đợt đầu tiên, rồi mới viết được tên, mô tả cho sản phẩm.'));
}

function batchDialog(b, reload) {
    const dlg = dialog(b ? 'Sửa tên đợt' : 'Thêm đợt');
    dlg.body.append(form([!b && field('Mã đợt', 'id', new Date().toLocaleDateString('sv-SE').slice(0, 7), { required: true, maxLength: 50, pattern: '[A-Za-z0-9._\\-]+', hint: 'Chữ không dấu, số. Không đổi được về sau' }),
        field('Tên đợt', 'name', b?.name, { required: true, maxLength: 150, placeholder: 'Đợt tháng 12/2026', hint: 'Khách thấy tên này trong app' })], b ? 'Lưu tên' : 'Tạo đợt', async (data) => {
        await api(b ? 'PATCH' : 'POST', b ? `/batches/${encodeURIComponent(b.id)}` : '/batches', data);
        dlg.close();
        toast(b ? 'Đã lưu tên đợt' : 'Đã tạo đợt');
        await reload();
    }));
}
