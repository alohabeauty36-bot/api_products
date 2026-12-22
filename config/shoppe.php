<?php

return [
    // Mở trang /cai-dat. Trống = tắt.
    'setup_key' => (string) env('SETUP_KEY', ''),
    'google_api_key' => (string) env('GOOGLE_API_KEY', ''),
    // Chỉ đổi khi chạy thử với máy chủ Google giả lập
    'google_api_base' => (string) env('GOOGLE_API_BASE', 'https://www.googleapis.com'),
    'google_token_url' => (string) env('GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
    // App từ bản này mới tải được file kho VIP qua máy chủ; bản cũ hơn chỉ nhận ảnh thường
    'vip_app_version' => '0.23.0',

    // Bản app đầu tiên nhận được cài đặt từ trang quản trị
    'config_app_version' => '0.19.0',

    // Số giờ khách được dùng tạm khi app không nối được máy chủ (đổi được ở trang quản trị, mục Gói)
    'offline_hours' => 24,
    // Đăng nhập sai quá số lần này trong số phút này thì phải chờ
    'login_tries' => 5,
    'login_minutes' => 5,
    // Giữ nhật ký gọi API, lỗi máy chủ trong số ngày này
    'log_days' => 30,
    'error_days' => 90,
    'ip_days' => 7,         // địa chỉ IP trong nhật ký, quá hạn thì xóa riêng cột này
    // Phiên của trang quản trị
    'admin_hours' => 12,

    // Các gói. null = không giới hạn. max_shops, max_devices là mức điền sẵn khi tạo tài khoản,
    // sau đó đổi được cho từng tài khoản. Gói Thường, VIP sửa được ở trang quản trị, mục Gói.
    'plans' => [
        'standard' => ['name' => 'Thường', 'max_shops' => 3, 'max_devices' => 1,
            'max_images' => 9, 'max_videos' => 2, 'multi_content' => false, 'vip_media' => false],
        'vip' => ['name' => 'VIP', 'max_shops' => null, 'max_devices' => 3,
            'max_images' => null, 'max_videos' => null, 'multi_content' => true, 'vip_media' => true],
        'admin' => ['name' => 'Quản trị', 'max_shops' => null, 'max_devices' => null,
            'max_images' => null, 'max_videos' => null, 'multi_content' => true, 'vip_media' => true],
    ],

    'product_lines' => ['Trà', 'Cà phê', 'Ngũ cốc', 'Khác'],
    'name_max' => 120,
    'description_max' => 3000,
    'gallery_need' => 8,
    'file_max_bytes' => 30 * 1024 * 1024,
];
