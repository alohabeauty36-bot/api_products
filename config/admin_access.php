<?php

// Quyền của nhân viên trên trang quản trị. Địa chỉ là phần sau v1/admin/ trong routes/api.php, viết "PHƯƠNG THỨC địa-chỉ", * là bất kỳ.
// API không nằm trong danh sách thì chỉ chủ (toàn quyền) gọi được, nên thêm API mới không vô tình mở cho nhân viên.
return [
    // Ai đăng nhập được cũng dùng được
    'any' => ['POST logout', 'GET settings', 'GET store/waiting', 'POST security/two-step', 'PUT security/two-step', 'DELETE security/two-step'],

    'permissions' => [
        'orders' => ['name' => 'Đơn hàng', 'about' => 'Xem và xử lý đơn, xác nhận tiền, xem khách hàng bán lẻ, xem và ẩn đánh giá',
            'allow' => ['GET store/orders', 'GET store/orders/{order}', 'PATCH store/orders/{order}', 'POST store/orders/confirm', 'GET store/customers', 'GET store/reviews', 'PATCH store/reviews/{review}']],
        'catalog' => ['name' => 'Hàng bán lẻ', 'about' => 'Giá, tồn kho, danh mục, quà đổi điểm, mã giảm giá, banner trên Mini App',
            'allow' => ['GET store/products', 'PUT products/{product}/retail', '* store/rewards', '* store/rewards/{reward}', '* store/coupons', '* store/coupons/{coupon}',
                '* store/categories', '* store/categories/{category}', '* store/banners', '* store/banners/{banner}', 'GET store/articles/plants']],
        'products' => ['name' => 'Kho hàng', 'about' => 'Thêm, sửa sản phẩm, tên, mô tả, ảnh và đợt nội dung. Không xóa được',
            'allow' => ['GET products', 'POST products', 'GET products/{product}', 'PUT products/{product}', 'PATCH products/{product}',
                'PUT products/{product}/contents/{batch}', 'PUT products/{product}/media', 'POST products/{product}/drive',
                'GET batches', 'POST batches', 'PUT batches/{batch}', 'PATCH batches/{batch}', 'POST batches/{batch}/activate', 'GET store/categories']],
        'report' => ['name' => 'Doanh thu bán lẻ', 'about' => 'Xem doanh thu, tải danh sách đơn kèm tên và số điện thoại khách',
            'allow' => ['GET store/report', 'GET store/report/orders']],
    ],
];
