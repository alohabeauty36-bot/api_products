<?php

// 34 tỉnh thành, chia miền để chọn nhanh khi đặt phí giao ở trang quản trị. Mã là mã nhà nước, phải khớp src/features/address/dia-gioi.json bên repo zalo-app-mini.

return [
    'Miền Bắc' => [['24', 'Bắc Ninh'], ['04', 'Cao Bằng'], ['11', 'Điện Biên'], ['01', 'Hà Nội'], ['31', 'Hải Phòng'], ['33', 'Hưng Yên'], ['12', 'Lai Châu'], ['20', 'Lạng Sơn'],
        ['15', 'Lào Cai'], ['37', 'Ninh Bình'], ['25', 'Phú Thọ'], ['22', 'Quảng Ninh'], ['14', 'Sơn La'], ['19', 'Thái Nguyên'], ['08', 'Tuyên Quang']],
    'Miền Trung' => [['48', 'Đà Nẵng'], ['66', 'Đắk Lắk'], ['52', 'Gia Lai'], ['42', 'Hà Tĩnh'], ['46', 'Huế'], ['56', 'Khánh Hòa'], ['68', 'Lâm Đồng'], ['40', 'Nghệ An'],
        ['51', 'Quảng Ngãi'], ['44', 'Quảng Trị'], ['38', 'Thanh Hóa']],
    'Miền Nam' => [['91', 'An Giang'], ['96', 'Cà Mau'], ['92', 'Cần Thơ'], ['75', 'Đồng Nai'], ['82', 'Đồng Tháp'], ['79', 'Hồ Chí Minh'], ['80', 'Tây Ninh'], ['86', 'Vĩnh Long']],
];
