<?php

// Các API app khách gọi, hiện ở trang quản trị, mục Quản lý API. Khóa là "PHƯƠNG THỨC địa-chỉ" như trong routes/api.php.
// auth: none | signed (đăng nhập và có chữ ký của máy). per: đếm giới hạn theo ip hay account. limit: lượt mỗi phút.
// off: cho tắt hay không; off_warning: hậu quả khi tắt.
return [
    'POST v1/auth/login' => ['name' => 'Đăng nhập', 'about' => 'Khách gõ tên, mật khẩu. App gửi kèm khóa công khai của máy', 'auth' => 'none', 'per' => 'ip', 'limit' => 20, 'off' => true,
        'off_warning' => 'Không ai đăng nhập mới được. Khách đang dùng không bị ảnh hưởng.'],
    'GET v1/me' => ['name' => 'Kiểm tra tài khoản, nhận cài đặt', 'about' => 'App hỏi khi mở và 30 phút một lần', 'auth' => 'signed', 'per' => 'account', 'limit' => 30, 'off' => true,
        'off_warning' => 'App của mọi khách chỉ dùng tạm được hết số giờ mất mạng trong mục Gói, sau đó dừng. Cài đặt mới không tới được app.'],
    'GET v1/products' => ['name' => 'Đồng bộ kho', 'about' => 'Danh sách sản phẩm, tên và mô tả', 'auth' => 'signed', 'per' => 'account', 'limit' => 60, 'off' => true,
        'off_warning' => 'Khách không đồng bộ được kho. Sản phẩm đã có trên máy vẫn còn.'],
    'GET v1/products/{id}/media' => ['name' => 'Lấy link ảnh, video', 'about' => 'App gọi trước mỗi lượt đăng', 'auth' => 'signed', 'per' => 'account', 'limit' => 180, 'off' => true,
        'off_warning' => 'Khách không đăng được sản phẩm lấy từ kho.'],
    'GET v1/products/{id}/media/{key}/file' => ['name' => 'Tải ảnh, video kho VIP', 'about' => 'Máy chủ lấy file trong thư mục VIP riêng tư rồi chuyển cho khách VIP', 'auth' => 'signed', 'per' => 'account', 'limit' => 120, 'off' => true,
        'off_warning' => 'Khách VIP chỉ đăng được bằng ảnh, video thường. Lượt đăng chọn trúng ảnh VIP sẽ lấy ảnh khác.'],
    'GET v1/app/latest' => ['name' => 'Hỏi bản mới', 'about' => 'App kiểm tra có bản cập nhật không', 'auth' => 'none', 'per' => 'ip', 'limit' => 60, 'off' => true,
        'off_warning' => 'App không biết có bản mới.'],
    'POST v1/app/errors' => ['name' => 'App báo lỗi', 'about' => 'App gửi lại các lượt gọi bị mất mạng', 'auth' => 'signed', 'per' => 'account', 'limit' => 10, 'off' => true,
        'off_warning' => 'Nhật ký không còn các lượt gọi không tới được máy chủ.'],
    'POST v1/shops' => ['name' => 'Khai shop trước khi đăng', 'about' => 'App gửi mã shop Shopee, máy chủ kiểm tra số shop của gói', 'auth' => 'signed', 'per' => 'account', 'limit' => 120, 'off' => true,
        'off_warning' => 'Máy chủ thôi giữ số shop: app cho đăng trên mọi shop, chỉ còn giới hạn tự đếm trong app.'],
    'POST v1/posts' => ['name' => 'Báo lượt đăng', 'about' => 'App gửi kết quả từng lượt đăng', 'auth' => 'signed', 'per' => 'account', 'limit' => 60, 'off' => true,
        'off_warning' => 'Không còn thống kê lượt đăng. App giữ lại và gửi khi bật lại.'],
    'GET v1/posts' => ['name' => 'Nhật ký đăng chung', 'about' => 'App lấy các lượt đăng của máy khác cùng tài khoản', 'auth' => 'signed', 'per' => 'account', 'limit' => 30, 'off' => true,
        'off_warning' => 'Các máy của cùng một khách không thấy lượt đăng của nhau. Kiểm tra trùng tên trên shop vẫn chạy.'],
    'POST v1/pay/sepay' => ['name' => 'SePay báo tiền về', 'about' => 'Ngân hàng báo giao dịch qua SePay, máy chủ tự gia hạn khách chuyển đúng mã và số tiền', 'auth' => 'none', 'per' => 'ip', 'limit' => 120, 'off' => true,
        'off_warning' => 'Khách chuyển khoản không được tự gia hạn. SePay gửi lại sau, hoặc bạn gia hạn tay.'],
    'POST v1/auth/logout' => ['name' => 'Đăng xuất', 'about' => 'Hủy phiên trên máy đó', 'auth' => 'none', 'per' => 'ip', 'limit' => 60, 'off' => false, 'off_warning' => ''],
    'v1/admin' => ['name' => 'Trang quản trị', 'about' => 'Mọi API của trang này', 'auth' => 'admin', 'per' => 'ip', 'limit' => 300, 'off' => false, 'off_warning' => ''],
];
