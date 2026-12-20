<?php

// Các cài đặt của app khách chỉnh được từ trang quản trị (mục Cài đặt app).
// Tên khóa và kiểu phải khớp app_shoppe/remote_config.py bên repo app-shoppe; thêm ở đây thì thêm cả bên đó.
// Kiểu: bool | int | number | text | select | time | range (hai số) | time_range (hai giờ).
// 'empty' => true: cho để trống. 'default': giá trị sẵn có trong app, để trang quản trị hiện cho biết.
// Bot token, Chat ID, proxy của khách là thông tin riêng trên máy khách nên không có ở đây.
return [
    'Đăng sản phẩm' => [
        'post_brand' => ['label' => 'Thương hiệu chung', 'type' => 'text', 'max' => 80, 'empty' => true, 'default' => 'Trà Mộc Tâm',
            'hint' => 'Dùng cho sản phẩm chưa có thương hiệu riêng. Phải có sẵn trong danh sách của Shopee'],
        'post_default_price' => ['label' => 'Giá mặc định', 'type' => 'int', 'min' => 0, 'max' => 1000000000, 'unit' => 'đồng', 'empty' => true, 'default' => null,
            'hint' => 'Dùng khi sản phẩm chưa có giá'],
        'post_default_stock' => ['label' => 'Kho mặc định', 'type' => 'int', 'min' => 0, 'max' => 10000000, 'empty' => true, 'default' => null,
            'hint' => 'Dùng khi sản phẩm chưa có số lượng kho'],
        'post_check_existing' => ['label' => 'Kiểm tra trùng tên trên shop trước khi đăng', 'type' => 'bool', 'default' => true,
            'hint' => 'Shop đã có sản phẩm cùng tên thì không đăng'],
        'post_auto_save' => ['label' => 'Tự bấm nút Lưu sau khi điền đủ', 'type' => 'bool', 'default' => false],
        'post_save_mode' => ['label' => 'Khi tự lưu thì bấm', 'type' => 'select', 'options' => ['show' => 'Lưu & Hiển thị', 'hide' => 'Lưu & Ẩn'], 'default' => 'show'],
        'post_tabs_per_profile' => ['label' => 'Số tab đăng cùng lúc mỗi shop', 'type' => 'int', 'min' => 1, 'max' => 10, 'unit' => 'tab', 'default' => 3],
    ],
    'Đăng theo nhịp' => [
        'post_pace' => ['label' => 'Đăng theo nhịp', 'type' => 'bool', 'default' => true, 'hint' => 'Tắt thì các lượt chạy ngay cùng lúc. Khách vẫn bấm được Chạy ngay cho từng lượt đang chờ'],
        'post_pace_per_day' => ['label' => 'Mỗi shop tối đa', 'type' => 'int', 'min' => 0, 'max' => 500, 'unit' => 'lượt mỗi ngày', 'default' => 10,
            'hint' => '0 là không giới hạn'],
        'post_pace_gap' => ['label' => 'Nghỉ giữa 2 lượt trên cùng shop', 'type' => 'range', 'min' => 0, 'max' => 240, 'unit' => 'phút', 'default' => [3, 8],
            'hint' => 'App chọn ngẫu nhiên trong khoảng này'],
        'post_pace_window' => ['label' => 'Chỉ đăng trong khung giờ', 'type' => 'time_range', 'default' => ['08:00', '22:00']],
    ],
    'Nội dung khác nhau giữa các shop' => [
        'post_var_spin' => ['label' => 'Mỗi shop một tên, mô tả khác nhau', 'type' => 'bool', 'default' => true,
            'hint' => 'Chỉ có tác dụng với gói được dùng nhiều tên, mô tả'],
        'post_var_shuffle' => ['label' => 'Đảo thứ tự các dòng gạch đầu dòng trong mô tả', 'type' => 'bool', 'default' => true],
        'post_var_price_pct' => ['label' => 'Giá chênh ngẫu nhiên giữa các shop', 'type' => 'number', 'min' => 0, 'max' => 20, 'step' => 0.5, 'unit' => '%', 'default' => 0,
            'hint' => '0 là giữ nguyên giá'],
        'post_var_price_round' => ['label' => 'Làm tròn giá tới', 'type' => 'select', 'options' => ['100' => '100 đồng', '500' => '500 đồng', '1000' => '1.000 đồng', '5000' => '5.000 đồng'], 'default' => '1000'],
    ],
    'Trình duyệt và proxy' => [
        'browser_channel' => ['label' => 'Trình duyệt', 'type' => 'select', 'options' => ['chrome' => 'Google Chrome', 'msedge' => 'Microsoft Edge', 'chromium' => 'Chromium'], 'default' => 'chrome',
            'hint' => 'Máy khách không có trình duyệt này thì app tự thử trình duyệt khác'],
        'open_delay_sec' => ['label' => 'Giãn cách khi mở nhiều shop', 'type' => 'int', 'min' => 0, 'max' => 120, 'unit' => 'giây', 'default' => 3],
        'check_before_open' => ['label' => 'Kiểm tra proxy trước khi mở shop', 'type' => 'bool', 'default' => true, 'hint' => 'Proxy chết thì không mở'],
        'check_workers' => ['label' => 'Số proxy kiểm tra cùng lúc', 'type' => 'int', 'min' => 1, 'max' => 32, 'default' => 8],
    ],
    'Báo tin và cập nhật' => [
        'tg_on_batch' => ['label' => 'Telegram: báo khi đợt đăng xong', 'type' => 'bool', 'default' => true,
            'hint' => 'Các mục Telegram chỉ chạy khi khách đã tự điền bot của họ'],
        'tg_on_problem' => ['label' => 'Telegram: báo khi lượt đăng lỗi hoặc cần xử lý', 'type' => 'bool', 'default' => true],
        'tg_on_health' => ['label' => 'Telegram: báo khi shop có vấn đề', 'type' => 'bool', 'default' => true],
        'tg_daily' => ['label' => 'Telegram: gửi tóm tắt mỗi ngày', 'type' => 'bool', 'default' => false],
        'tg_daily_time' => ['label' => 'Giờ gửi tóm tắt', 'type' => 'time', 'default' => '21:00'],
        'auto_check_update' => ['label' => 'Tự kiểm tra bản mới của app', 'type' => 'bool', 'default' => true],
    ],
];
