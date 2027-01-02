'use strict';
// Bài viết ở trang Tin tức của Zalo Mini App: tab Tin tức của Bán lẻ. Chỉ chủ thấy.

const TOPICS = { herb: 'Cỏ cây', remedy: 'Bài thuốc dân gian', health: 'Sức khỏe' };
const articleFilter = { q: '', status: '' };

/** Tải mỗi khi mở tab. */
async function showArticles(box) {
    const list = await listBox({ path: '/store/articles', filter: articleFilter, search: 'Tìm tiêu đề, tóm tắt', nested: true,
        states: [['', 'Tất cả', 'total'], ['on', 'Đang đăng', 'on'], ['draft', 'Bản nháp', 'draft'], ...Object.entries(TOPICS).map(([key, name]) => [key, name, key])],
        heads: ['Bài viết', 'Mục', 'Ngày đăng', 'Trên Mini App'], empty: 'Chưa có bài nào. Mini App ẩn trang Tin tức cho tới khi có bài đầu tiên.',
        row: (a, reload) => ({ open: () => articleDialog(a, reload), cells: [h('td', {}, link(a.title, () => articleDialog(a, reload)), sub(a.summary)), TOPICS[a.topic], day(a.published_at),
            a.active ? tag('Đang đăng', 'ok') : tag('Bản nháp')] }) });
    box.replaceChildren(h('div', { className: 'head' }, h('p', { className: 'muted' }, 'Bài viết khách đọc ở trang Tin tức của Mini App, bài mới đăng đứng trước. Cuối mỗi bài Mini App tự ghi: bài để tham khảo, không thay lời khuyên của bác sĩ.'),
        button('Viết bài', () => articleDialog({ topic: articleFilter.status in TOPICS ? articleFilter.status : 'herb' }, list.load), 'primary')),
    h('div', { className: 'notice act' }, 'Đừng nhắc sản phẩm của cửa hàng trong bài nói về chữa bệnh, và chỉ gắn vào sản phẩm những bài giới thiệu cây. Trà, bánh là thực phẩm, viết như thuốc là vi phạm quy định quảng cáo và có thể làm Zalo từ chối duyệt app.'),
    ...list.nodes);
}

/** Vẽ các khối nội dung gần giống Mini App. */
const articleBlock = (b) => ({ heading: () => h('h2', {}, b.text), text: () => h('p', {}, b.text), list: () => h('ul', {}, b.items.map((text) => h('li', {}, text))),
    image: () => h('img', { src: b.image, alt: '', onerror: (e) => e.target.replaceWith(h('p', { className: 'notice error' }, 'Ảnh không tải được. Kiểm tra link và quyền chia sẻ trên Drive.')) }) })[b.type]();

/** Xem thử chữ đang gõ. head: phần đứng trên nội dung. */
async function previewText(text, head) {
    const { blocks } = await api('POST', '/store/articles/preview', { body: text });
    dialog('Xem thử').body.append(h('div', { className: 'article' }, head, blocks.map(articleBlock)));
}

/** Ô soạn bài kèm các nút thêm tiêu đề, ý, ảnh, xem thử. Dùng cho bài viết và mô tả riêng của sản phẩm trên website. */
function writeField(label, name, value, opts, head) {
    const body = field(label, name, value, { type: 'textarea', className: 'long', maxLength: 20000, ...opts });
    const area = body.querySelector('textarea');
    /** Thêm một dòng mẫu ở chỗ con trỏ, luôn đứng đầu dòng. */
    const insert = (text, gap = '\n') => {
        const at = area.selectionEnd;
        const before = area.value.slice(0, at);
        const lead = before === '' || before.endsWith(gap) ? '' : gap === '\n\n' && before.endsWith('\n') ? '\n' : gap;
        area.setRangeText(lead + text, at, at, 'end');
        area.dispatchEvent(new Event('input', { bubbles: true }));
        area.focus();
    };
    return [h('div', { className: 'bar tools' }, button('Thêm tiêu đề mục', () => insert('## ', '\n\n')), button('Thêm ý', () => insert('- ')), button('Thêm ảnh', () => insert('[ảnh] https://', '\n\n')),
        !settings.permissions && button('Xem thử', () => previewText(area.value, head()))), body];       // API xem thử chỉ chủ gọi được
}

function articleDialog(a, reload) {
    const dlg = dialog(a.id ? 'Sửa bài viết' : 'Viết bài', { tall: true });
    const done = async (text) => { dlg.close(); toast(text); await reload(); };
    const plant = field('Tên cây', 'plant', a.plant, { maxLength: 40, placeholder: 'Tía tô', hint: 'Tên ngắn trên thẻ khi gắn bài vào sản phẩm, ở Bán lẻ, tab Sản phẩm. Bỏ trống thì dùng tiêu đề' });
    const pick = (topic) => { plant.hidden = plant.querySelector('input').disabled = topic !== 'herb'; };
    pick(a.topic);
    const box = form([h('div', { className: 'grid' }, field('Mục', 'topic', a.topic, { options: Object.entries(TOPICS), onchange: (e) => pick(e.target.value) }), plant,
        field('Link ảnh bìa', 'image', a.image, { maxLength: 500, hint: 'Không bắt buộc. File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết' })),
    field('Tiêu đề', 'title', a.title, { required: true, maxLength: 150, placeholder: 'Cây tía tô: đặc điểm và cách dùng trong bếp' }),
    slugField(a.slug, 'tiêu đề'),
    field('Tóm tắt', 'summary', a.summary, { maxLength: 300, hint: 'Một, hai câu hiện dưới tiêu đề ở danh sách và trên Google. Mỗi bài nên viết khác nhau' }),
    ...writeField('Nội dung', 'body', a.body, { required: true, hint: 'Để một dòng trống là sang đoạn mới. Dòng có dấu ## ở đầu là tiêu đề mục, dấu - ở đầu là một ý.' },
        () => [h('p', { className: 'muted' }, TOPICS[box.elements.topic.value]), h('h1', {}, box.elements.title.value || 'Chưa có tiêu đề')]),
    field('Nguồn tham khảo', 'source', a.source, { maxLength: 300, hint: 'Tên sách, bài viết hoặc người đã hỏi. Khách thấy ở cuối bài. Nên có với bài thuốc và bài về sức khỏe' }),
    checkbox('Đăng lên Mini App', 'active', a.active, 'Chưa tích thì lưu làm bản nháp, khách chưa thấy.')], 'Lưu bài viết', async (data) => {
        const saved = await api(a.id ? 'PUT' : 'POST', `/store/articles${a.id ? `/${a.id}` : ''}`, data);
        delete box.dataset.dirty;
        await done(`${data.active ? 'Đã đăng bài viết' : 'Đã lưu bản nháp'}${saved.same_summary ? `. Tóm tắt đang giống bài "${saved.same_summary}", nên viết câu khác để Google phân biệt hai bài` : ''}`);
    }, a.id ? [button('Xóa', async () => {
        if (!(await ask('Xóa bài viết này?', 'Bài xóa rồi không lấy lại được. Muốn ẩn tạm thì bỏ tích Đăng lên Mini App.', 'Xóa', true))) return;
        await api('DELETE', `/store/articles/${a.id}`);
        delete box.dataset.dirty;
        await done('Đã xóa bài viết');
    }, 'danger')] : []);
    dlg.body.append(box);
}
