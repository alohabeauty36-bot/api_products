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

async function previewArticle(box) {
    const value = (name) => box.elements[name].value;
    const { blocks } = await api('POST', '/store/articles/preview', { body: value('body') });
    dialog('Xem thử').body.append(h('div', { className: 'article' }, h('p', { className: 'muted' }, TOPICS[value('topic')]), h('h1', {}, value('title') || 'Chưa có tiêu đề'), blocks.map(articleBlock)));
}

function articleDialog(a, reload) {
    const dlg = dialog(a.id ? 'Sửa bài viết' : 'Viết bài', { tall: true });
    const done = async (text) => { dlg.close(); toast(text); await reload(); };
    const body = field('Nội dung', 'body', a.body, { type: 'textarea', className: 'long', required: true, maxLength: 20000, hint: 'Để một dòng trống là sang đoạn mới. Dòng có dấu ## ở đầu là tiêu đề mục, dấu - ở đầu là một ý.' });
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
    const plant = field('Tên cây', 'plant', a.plant, { maxLength: 40, placeholder: 'Tía tô', hint: 'Tên ngắn trên thẻ khi gắn bài vào sản phẩm, ở Bán lẻ, tab Sản phẩm. Bỏ trống thì dùng tiêu đề' });
    const pick = (topic) => { plant.hidden = plant.querySelector('input').disabled = topic !== 'herb'; };
    pick(a.topic);
    const box = form([h('div', { className: 'grid' }, field('Mục', 'topic', a.topic, { options: Object.entries(TOPICS), onchange: (e) => pick(e.target.value) }), plant,
        field('Link ảnh bìa', 'image', a.image, { maxLength: 500, hint: 'Không bắt buộc. File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết' })),
    field('Tiêu đề', 'title', a.title, { required: true, maxLength: 150, placeholder: 'Cây tía tô: đặc điểm và cách dùng trong bếp' }),
    slugField(a.slug, 'tiêu đề'),
    field('Tóm tắt', 'summary', a.summary, { maxLength: 300, hint: 'Một, hai câu hiện dưới tiêu đề ở danh sách' }),
    h('div', { className: 'bar tools' }, button('Thêm tiêu đề mục', () => insert('## ', '\n\n')), button('Thêm ý', () => insert('- ')), button('Thêm ảnh', () => insert('[ảnh] https://', '\n\n')), button('Xem thử', () => previewArticle(box))),
    body,
    field('Nguồn tham khảo', 'source', a.source, { maxLength: 300, hint: 'Tên sách, bài viết hoặc người đã hỏi. Khách thấy ở cuối bài. Nên có với bài thuốc và bài về sức khỏe' }),
    checkbox('Đăng lên Mini App', 'active', a.active, 'Chưa tích thì lưu làm bản nháp, khách chưa thấy.')], 'Lưu bài viết', async (data) => {
        await api(a.id ? 'PUT' : 'POST', `/store/articles${a.id ? `/${a.id}` : ''}`, data);
        delete box.dataset.dirty;
        await done(data.active ? 'Đã đăng bài viết' : 'Đã lưu bản nháp');
    }, a.id ? [button('Xóa', async () => {
        if (!(await ask('Xóa bài viết này?', 'Bài xóa rồi không lấy lại được. Muốn ẩn tạm thì bỏ tích Đăng lên Mini App.', 'Xóa', true))) return;
        await api('DELETE', `/store/articles/${a.id}`);
        delete box.dataset.dirty;
        await done('Đã xóa bài viết');
    }, 'danger')] : []);
    dlg.body.append(box);
}
