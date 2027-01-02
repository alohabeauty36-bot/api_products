'use strict';
// Trang Website: thương hiệu, màu, liên hệ, phần nào hiện và thứ tự trên website bán hàng.

async function showWebsite(main, tab) {
    openParts.website = tab || openParts.website;
    const box = h('div', { className: 'card' }, siteForm(await api('GET', '/store/site')));
    main.replaceChildren(pageHead('Website', 'Giao diện và kết nối riêng của website. Sản phẩm, đơn hàng, phí giao, ưu đãi dùng chung với Zalo Mini App, xem ở Bán lẻ.'), box);
}

function siteForm(c) {
    const sections = sectionEditor(c);
    const benefits = benefitEditor(c);
    const hidden = new Set(c.hidden);
    const toggles = Object.entries(c.part_names).map(([key, name]) => checkbox(name, `part_${key}`, !hidden.has(key)));
    const grid = (...fields) => h('div', { className: 'grid' }, fields);
    const shown = (src) => src && logoImage(src);
    const drive = 'File trên Drive phải chia sẻ cho Bất kỳ ai có đường liên kết.';
    const colors = ['color', 'accent'];
    const reset = h('button', { type: 'button', onclick: () => {
        colors.forEach((key) => { out.querySelector(`[name=${key}]`).value = c.default_colors[key]; });
        out.dataset.dirty = '1';
    } }, 'Về màu gốc');
    const out = form(clean([
        h('p', {}, 'Lưu xong, mở lại website là thấy. Riêng tiêu đề, mô tả trên Google, ảnh chia sẻ và biểu tượng cập nhật ở lần xuất web kế tiếp.'),
        !c.web_url && h('p', { className: 'notice' }, 'Chưa điền Địa chỉ website ở phần Kết nối, nên website chưa lấy được thay đổi.'),
        parts('website', [
            ['thuong-hieu', 'Thương hiệu', [
                h('h3', {}, 'Thương hiệu'),
                grid(field('Tên thương hiệu', 'name', c.name, { maxLength: 100, placeholder: c.store_name, hint: 'Bỏ trống thì dùng Tên cửa hàng ở Bán lẻ, Cài đặt cửa hàng' }),
                    field('Khẩu hiệu', 'tagline', c.tagline, { maxLength: 100, placeholder: 'Trà, cà phê, bánh mứt và quà tặng', hint: 'Đi sau tên thương hiệu trên Google' }),
                    field('Link logo', 'logo', c.logo, { maxLength: 500, hint: `Nằm trên nền màu chính nên dùng ảnh nền trong suốt. ${drive} Bỏ trống thì dùng logo ở Bán lẻ, Cài đặt cửa hàng` }),
                    field('Link biểu tượng', 'icon', c.icon, { maxLength: 500, hint: 'Ảnh vuông nhỏ trên thẻ trình duyệt và trên Google. Bỏ trống thì dùng biểu tượng có sẵn' }),
                    field('Link ảnh chia sẻ', 'share_image', c.share_image, { maxLength: 500, hint: 'Hiện khi gửi link web qua Zalo, Facebook. Ảnh ngang 1200 x 630' })),
                shown(c.previews.logo),
                checkbox('Hiện tên bên cạnh logo', 'show_name', c.show_name, 'Bỏ tích khi trong logo đã có chữ tên thương hiệu.'),
                field('Lời giới thiệu ở chân trang', 'intro', c.intro, { type: 'textarea', rows: 2, maxLength: 300 }),
                h('h3', {}, 'Màu sắc'),
                grid(field('Màu chính', 'color', c.color, { type: 'color', hint: 'Đầu trang, nút bấm, chân trang. Chọn màu đậm vì chữ trên đó màu trắng' }),
                    field('Màu nhấn', 'accent', c.accent, { type: 'color', hint: 'Khung lớn đầu trang chủ, nút Tìm, dòng thông báo. Chọn màu sáng vì chữ trên đó màu đen' })),
                h('div', { className: 'bar' }, reset)]],
            ['trang-chu', 'Trang chủ', [
                h('h3', {}, 'Các phần ở trang chủ'),
                h('p', { className: 'muted' }, 'Bỏ tích để ẩn, bấm Lên, Xuống để đổi chỗ, gõ tiêu đề mới nếu muốn. Phần chưa có gì để hiện (không có món giảm giá, chưa có bài viết) thì web tự ẩn.'),
                sections.node,
                h('h3', {}, 'Lợi ích khi mua'),
                h('p', { className: 'muted' }, 'Tối đa 4 dòng. Chỉ ghi điều cửa hàng làm được. Bỏ trống cả 4 thì web tự ghi theo phí giao và điểm đang đặt.'),
                benefits.node]],
            ['an-hien', 'Ẩn hiện, thông báo', [
                h('h3', {}, 'Phần khác trên web'),
                h('p', { className: 'muted' }, 'Bỏ tích để ẩn.'),
                h('div', { className: 'plant-list' }, toggles),
                h('h3', {}, 'Dòng thông báo trên cùng'),
                checkbox('Hiện dòng thông báo', 'notice_on', c.notice_on, 'Ví dụ báo nghỉ lễ, báo chương trình khuyến mãi. Hiện ở mọi trang.'),
                grid(field('Nội dung', 'notice', c.notice, { maxLength: 160 }), field('Bấm vào mở', 'notice_link', c.notice_link, { maxLength: 300, placeholder: '/giam-gia', hint: 'Trang trong web bắt đầu bằng dấu /. Bỏ trống thì không bấm được' }))]],
            ['lien-he', 'Liên hệ, người bán', [
                h('h3', {}, 'Liên hệ và mạng xã hội'),
                h('p', { className: 'muted' }, 'Số điện thoại lấy từ Bán lẻ, Cài đặt cửa hàng. Ô nào trống thì web không hiện.'),
                grid(field('Email', 'email', c.email, { type: 'email', maxLength: 100 }), field('Giờ làm việc', 'hours', c.hours, { maxLength: 100, placeholder: '8h đến 21h mỗi ngày' }),
                    field('Link Zalo', 'zalo_url', c.zalo_url, { maxLength: 300, placeholder: 'https://zalo.me/...', hint: 'Bỏ trống thì nút nhắn Zalo dùng số điện thoại cửa hàng' }),
                    field('Facebook', 'facebook', c.facebook, { maxLength: 300, placeholder: 'https://www.facebook.com/...' }), field('TikTok', 'tiktok', c.tiktok, { maxLength: 300, placeholder: 'https://www.tiktok.com/@...' }),
                    field('YouTube', 'youtube', c.youtube, { maxLength: 300, placeholder: 'https://www.youtube.com/@...' }), field('Link bản đồ', 'map_url', c.map_url, { maxLength: 300, hint: 'Mở Google Maps, bấm Chia sẻ rồi chép link' })),
                h('h3', {}, 'Người bán'),
                h('p', { className: 'muted' }, 'Hiện ở chân trang. Luật yêu cầu website bán hàng ghi rõ người bán, nên điền đủ trước khi mở bán.'),
                grid(field('Tên người bán hoặc hộ kinh doanh', 'seller_name', c.seller_name, { maxLength: 150 }), field('Địa chỉ', 'seller_address', c.seller_address, { maxLength: 250 }), field('Mã số thuế', 'seller_tax', c.seller_tax, { maxLength: 14 }),
                    field('Giấy đăng ký kinh doanh', 'seller_license', c.seller_license, { maxLength: 200, hint: 'Số giấy, ngày cấp, nơi cấp' }), field('Link thông báo với Bộ Công Thương', 'bct_url', c.bct_url, { maxLength: 300, hint: 'Chỉ điền sau khi online.gov.vn đã duyệt' }))]],
            ['google', 'Google', [
                h('h3', {}, 'Trang chủ trên Google'),
                grid(field('Tiêu đề', 'home_title', c.home_title, { maxLength: 100, hint: 'Nên dưới 60 chữ cái. Bỏ trống thì ghép tên và khẩu hiệu' })),
                field('Mô tả', 'home_description', c.home_description, { type: 'textarea', rows: 2, maxLength: 300, hint: 'Nên dưới 160 chữ cái. Bỏ trống thì web tự ghi theo danh mục' })]],
            ['ket-noi', 'Kết nối', [
                h('h3', {}, 'Website bán hàng'),
                h('p', { className: 'muted' }, 'Để website gọi được máy chủ này và khách đăng nhập được bằng Google. Chưa có Client ID thì khách vẫn mua được không cần tài khoản.'),
                h('ol', { className: 'steps' }, h('li', {}, 'Vào console.cloud.google.com, mục APIs & Services, Credentials, tạo OAuth client ID loại Web application.'),
                    h('li', {}, 'Ô Authorized JavaScript origins dán đúng địa chỉ website điền dưới đây.'), h('li', {}, 'Chép Client ID về đây. Không cần Client Secret.')),
                h('div', { className: 'grid' }, field('Địa chỉ website', 'web_url', c.web_url, { placeholder: 'https://tramoctam.vn', maxLength: 200, hint: 'Chỉ gồm https và tên miền. Có www hay không phải đúng như địa chỉ khách thấy' }), field('Client ID của Google', 'google_client_id', c.google_client_id, { maxLength: 200, autocomplete: 'off' }))]],
        ], (key) => setTab('website', key)),
    ]), 'Lưu cài đặt website', async (data) => {
        data.hidden = Object.keys(c.part_names).filter((key) => !data[`part_${key}`]);
        for (const key of Object.keys(data)) if (key.startsWith('part_')) delete data[key];
        const { web_url, google_client_id, ...site } = data;
        if ((web_url ?? '') !== c.web_url || (google_client_id ?? '') !== c.google_client_id) await api('PUT', '/store/settings', { web_url, google_client_id });
        await api('PUT', '/store/site', { ...site, sections: sections.read(), benefits: benefits.read() });
        delete out.dataset.dirty;
        toast('Đã lưu. Mở lại website để xem.');
        await open('website', openParts.website);
    }, c.web_url ? [h('a', { href: c.web_url, target: '_blank', rel: 'noopener' }, 'Mở website')] : []);
    return out;
}

/** Các phần trang chủ: ẩn hiện, đổi chỗ, đặt tiêu đề. */
function sectionEditor(c) {
    const titled = ['sale', 'best', 'news'];        // phần khác không có dòng tiêu đề trên web
    const rows = h('div');
    const draw = () => [...rows.children].forEach((row, i, all) => { const [up, down] = row.querySelectorAll('button'); up.disabled = i === 0; down.disabled = i === all.length - 1; });
    const move = (text, label, run) => h('button', { type: 'button', ariaLabel: label, onclick: (e) => { run(); e.target.closest('form').dataset.dirty = '1'; draw(); if (!e.target.disabled) e.target.focus(); } }, text);
    for (const s of c.sections) {
        const name = c.section_names[s.key];
        const row = h('div', { className: 'variant' }, checkbox(name, '', s.on), titled.includes(s.key) ? field('Tiêu đề', '', s.title, { maxLength: 60, placeholder: name }) : h('span'),
            h('div', { className: 'bar' }, move('Lên', `Đưa ${name} lên trên`, () => row.previousElementSibling?.before(row)), move('Xuống', `Đưa ${name} xuống dưới`, () => row.nextElementSibling?.after(row))));
        row.dataset.key = s.key;
        rows.append(row);
    }
    draw();
    return { node: rows, read: () => [...rows.children].map((row) => ({ key: row.dataset.key, on: row.querySelector('[type=checkbox]').checked, title: row.querySelector('input:not([type=checkbox])')?.value.trim() ?? '' })) };
}

function benefitEditor(c) {
    const icons = Object.entries(c.icon_names);
    const rows = [0, 1, 2, 3].map((i) => {
        const b = c.benefits[i];
        const node = h('div', { className: 'grid' }, field(`Dòng ${i + 1}`, '', b?.text, { maxLength: 60 }), field('Hình', '', b?.icon ?? icons[i][0], { options: icons }));
        return { node, text: node.querySelector('input'), icon: node.querySelector('select') };
    });
    return { node: h('div', {}, rows.map((r) => r.node)), read: () => rows.filter((r) => r.text.value.trim()).map((r) => ({ icon: r.icon.value, text: r.text.value.trim() })) };
}
