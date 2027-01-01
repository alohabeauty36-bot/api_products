<?php

// Zalo Mini App gọi API từ trang h5.zdn.vn. Địa chỉ website bán hàng do StoreCors thêm vào. Chỉ mở phần bán lẻ, không mở API của app và trang quản trị.
return [
    'paths' => ['v1/store', 'v1/store/*'],
    'allowed_origins' => ['https://h5.zdn.vn', 'zbrowser://h5.zdn.vn'],
    'max_age' => 7200,
];
