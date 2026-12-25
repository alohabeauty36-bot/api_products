# Cửa sổ đẩy code trong thư mục này lên hosting qua FTPS. Mở bằng day-len-hosting.bat.
# Chỉ gửi các thư mục, file ở $guiLen, và .gitkeep để tạo thư mục storage; không gửi .env hay dữ liệu trong storage.
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms, System.Drawing
[Windows.Forms.Application]::EnableVisualStyles()
[Console]::OutputEncoding = [Text.Encoding]::UTF8
# Không có BOM ở đầu, vì curl đọc BOM thành tên lệnh lạ
$OutputEncoding = [Console]::InputEncoding = New-Object Text.UTF8Encoding $false
$env:GIT_TERMINAL_PROMPT = '0'
Set-Location -LiteralPath $PSScriptRoot

$guiLen = 'vendor', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes', 'app', 'public', '.htaccess', 'artisan', 'composer.json', 'composer.lock', '.env.example'
$cacLoi = @{
    6  = 'Không tìm thấy máy chủ FTP. Kiểm tra ô Máy chủ FTP và mạng.'
    7  = 'Không nối được tới máy chủ FTP. Kiểm tra ô Máy chủ FTP và mạng.'
    9  = 'Không vào được thư mục trên hosting. Kiểm tra ô Thư mục trên hosting.'
    28 = 'Máy chủ FTP không trả lời. Thử lại sau ít phút.'
    60 = 'Chứng chỉ của máy chủ FTP không khớp tên. Điền tên máy chủ FTP ghi trong hPanel, hoặc chọn cách đăng "FTPS, bỏ qua chứng chỉ".'
    64 = 'Máy chủ này không hỗ trợ FTPS. Hỏi hosting cách bật FTPS.'
    67 = 'Sai tài khoản hoặc mật khẩu FTP. Xem lại trong hPanel, mục FTP Accounts.'
}

# Cấu hình và danh sách file đã đẩy nằm ngoài thư mục code; mật khẩu do Windows mã hóa theo tài khoản đang đăng nhập
$noiLuu = Join-Path $env:LOCALAPPDATA 'AppShoppe'
$fileCauHinh = Join-Path $noiLuu 'hosting.xml'
$fileDaDay = Join-Path $noiLuu 'da-day.xml'
$cauHinh = if (Test-Path $fileCauHinh) { Import-Clixml $fileCauHinh } else { @{May = ''; ThuMuc = ''; Cach = 0; TaiKhoan = $null} }

function Save-CauHinh {
    $may = $oMay.Text.Trim() -replace '^ftps?://' -replace '/.*$'
    $ten = $oTen.Text.Trim()
    if (-not $may -or -not $ten) { throw 'Điền Máy chủ FTP và Tài khoản FTP trước.' }
    if ($oMatKhau.Text) { $matKhau = ConvertTo-SecureString $oMatKhau.Text -AsPlainText -Force }
    elseif ($cauHinh.TaiKhoan) { $matKhau = $cauHinh.TaiKhoan.Password }
    else { throw 'Điền Mật khẩu FTP.' }
    $script:cauHinh = @{May = $may; ThuMuc = $oThuMuc.Text.Trim().Replace('\', '/').Trim('/'); Cach = $oCach.SelectedIndex
        TaiKhoan = New-Object Management.Automation.PSCredential $ten, $matKhau}
    [void](New-Item $noiLuu -ItemType Directory -Force)
    $cauHinh | Export-Clixml $fileCauHinh
    $oMatKhau.Text = ''
}

function Get-DiaChi([string]$file) {
    $duong = ("$($cauHinh.ThuMuc)/$file".Trim('/') -split '/' | ForEach-Object { [Uri]::EscapeDataString($_) }) -join '/'
    "ftp://$($cauHinh.May)/$duong"
}

# Lệnh cho curl đi qua đầu vào chuẩn, nên mật khẩu không nằm trên dòng lệnh hay trong file tạm
function Invoke-Ftp([string[]]$lenh) {
    $khoa = "$($cauHinh.TaiKhoan.UserName):$($cauHinh.TaiKhoan.GetNetworkCredential().Password)".Replace('\', '\\').Replace('"', '\"')
    # TLS 1.3 của curl trên Windows bị treo khi gửi nhiều file cùng lúc
    $chung = "user = `"$khoa`"", 'ssl-reqd', 'tls-max = 1.2', 'globoff', 'connect-timeout = 20', 'speed-limit = 1', 'speed-time = 60'
    if ($cauHinh.Cach -eq 1) { $chung += 'insecure' }
    $ra = (($chung + $lenh) -join "`n") | & curl.exe -sS --stderr - -K -
    if ($LASTEXITCODE) {
        $loi = $cacLoi[$LASTEXITCODE]
        if (-not $loi) { $loi = 'Hosting từ chối. Bấm lại để thử tiếp.' }
        $e = New-Object Exception "$loi`n`n$($ra -join "`n")"
        $e.Data['ma'] = $LASTEXITCODE
        throw $e
    }
}

# Thư mục trên hosting đã có máy chủ App Shoppe chưa
function Test-Hosting {
    try { Invoke-Ftp "url = `"ftp://$($cauHinh.May)/`"", 'head', "quote = `"MDTM $("$($cauHinh.ThuMuc)/config/shoppe.php".Trim('/'))`"", 'output = "NUL"'; $true }
    catch {
        if ($_.Exception.Data['ma'] -ne 21) { throw }
        $false
    }
}

function Invoke-Lenh([string]$lenh, [string]$loi) {
    $ra = cmd /c "$lenh 2>&1"
    if ($LASTEXITCODE) { throw "$loi`n`n$($ra -join "`n")" }
}

function Get-GoiThuVien([string]$file) {
    if (-not (Test-Path $file)) { return }
    $chu = ([IO.File]::ReadAllText((Resolve-Path $file)) -split '"packages-dev"')[0]
    [regex]::Matches($chu, '"name": "([^"]+)",\s+"version": "([^"]+)"') | ForEach-Object { "$($_.Groups[1]) $($_.Groups[2])" }
}

function Update-Code {
    if ((Test-Path .git) -and (Get-Command git -ErrorAction SilentlyContinue)) {
        Show-TrangThai 'Đang lấy bản mới từ GitHub...'
        Invoke-Lenh 'git pull --ff-only' 'Không lấy được bản mới từ GitHub nên chưa đẩy gì. Mở thư mục này bằng công cụ Git của bạn, xử lý lỗi dưới đây rồi bấm lại.'
    }
    $daCai = @(Get-GoiThuVien 'vendor/composer/installed.json')
    if (@(Get-GoiThuVien 'composer.lock' | Where-Object { $_ -notin $daCai }).Count) {
        Show-TrangThai 'Đang cài thư viện PHP...'
        Invoke-Lenh 'composer install --no-dev --no-interaction --no-progress' 'Thư viện PHP (thư mục vendor) thiếu hoặc cũ và không tự cài được. Cài PHP 8.3 và Composer, hoặc giải nén may-chu-app-shoppe.zip mới nhất đè vào thư mục này, rồi bấm lại.'
    }
}

function Send-Code {
    Update-Code
    Show-TrangThai 'Đang kiểm tra hosting...'
    $daCo = Test-Hosting
    if (-not $daCo -and -not (Confirm-CaiMoi)) { return 'Chưa đẩy gì.' }
    Show-TrangThai 'Đang so sánh file...'
    $dich = "$($cauHinh.May)/$($cauHinh.ThuMuc)"
    $daDay = @{}
    if (Test-Path $fileDaDay) {
        $cu = Import-Clixml $fileDaDay
        if ($daCo -and $cu.Dich -eq $dich) { $daDay = $cu.File }
    }
    $sha = [Security.Cryptography.SHA256]::Create()
    $moi = @(foreach ($f in @(Get-ChildItem $guiLen -Recurse -File -Force) + @(Get-ChildItem storage -Recurse -File -Force -Filter .gitkeep)) {
        $ten = $f.FullName.Substring($PSScriptRoot.Length + 1).Replace('\', '/')
        # bootstrap/cache có thể chứa cấu hình của máy này; hosting chỉ cần danh sách gói
        if ($ten -like 'bootstrap/cache/*' -and $ten -ne 'bootstrap/cache/packages.php') { continue }
        $ma = [Convert]::ToBase64String($sha.ComputeHash([IO.File]::ReadAllBytes($f.FullName)))
        if ($daDay[$ten] -ne $ma) { [pscustomobject]@{Ten = $ten; Ma = $ma} }
    })
    for ($i = 0; $i -lt $moi.Count; $i += 100) {
        Show-TrangThai "Đang đẩy $i/$($moi.Count) file..."
        $dot = $moi[$i..([Math]::Min($i + 99, $moi.Count - 1))]
        Invoke-Ftp (@('ftp-create-dirs', 'parallel', 'parallel-max = 5', 'fail-early') +
            ($dot | ForEach-Object { "upload-file = `"$($_.Ten)`""; "url = `"$(Get-DiaChi $_.Ten)`"" }))
        # Ghi lại sau mỗi đợt: đứt mạng thì lần sau đẩy tiếp phần còn lại
        $dot | ForEach-Object { $daDay[$_.Ten] = $_.Ma }
        @{Dich = $dich; File = $daDay} | Export-Clixml $fileDaDay
    }
    if (-not $moi.Count) { return 'Không có file nào thay đổi, hosting đã là bản này.' }
    $xong = "Đã đẩy $($moi.Count) file lên hosting."
    if (-not $daCo) { return "$xong`n`nCài lần đầu: làm tiếp từ bước chép .env.example thành .env trong README.md." }
    if ($moi.Ten -like 'database/migrations/*') {
        $xong += "`n`nBản này có thể có bảng mới: điền SETUP_KEY trong .env trên hosting, mở trang /cai-dat, bỏ trống tên và mật khẩu, bấm Cài đặt, rồi xóa trống SETUP_KEY."
    }
    $xong
}

function Show-TrangThai([string]$chu) {
    $nhan.Text = $chu
    [Windows.Forms.Application]::DoEvents()
}

function Show-LanCuoi {
    $nhan.Text = if (Test-Path $fileDaDay) { 'Đăng lần cuối ' + (Get-Item $fileDaDay).LastWriteTime.ToString('HH:mm dd/MM') } else { 'Chưa đăng lần nào' }
}

function Show-ThongBao([string]$chu, [string]$kieu) {
    [void][Windows.Forms.MessageBox]::Show($form, $chu, $form.Text, 'OK', $kieu)
}

function Confirm-CaiMoi {
    [Windows.Forms.MessageBox]::Show($form, "Thư mục /$($cauHinh.ThuMuc) chưa có máy chủ App Shoppe. Nếu ở đó có trang web khác, file trùng tên sẽ bị ghi đè.`n`nVẫn đẩy vào đây?",
        $form.Text, 'YesNo', 'Warning', 'Button2') -eq 'Yes'
}

function Invoke-Nut([scriptblock]$viec) {
    $form.Enabled = $false
    try { $chu = & $viec; $kieu = 'Information' } catch { $chu = $_.Exception.Message; $kieu = 'Warning' }
    $form.Enabled = $true
    Show-LanCuoi
    Show-ThongBao $chu $kieu
}

$form = New-Object Windows.Forms.Form -Property @{Text = 'Kết nối hosting'; ClientSize = '760, 300'; StartPosition = 'CenterScreen'
    FormBorderStyle = 'FixedSingle'; MaximizeBox = $false; BackColor = 'White'; Font = New-Object Drawing.Font 'Segoe UI', 10}

function Add-O([string]$nhanO, $o, [int]$x, [int]$y, [int]$rong) {
    $form.Controls.Add((New-Object Windows.Forms.Label -Property @{Text = $nhanO; Location = "$x, $y"; AutoSize = $true}))
    $o.Location = "$x, $($y + 24)"
    $o.Width = $rong
    $form.Controls.Add($o)
    $o
}

function Add-Nut([string]$chu, [int]$x, [int]$rong, [scriptblock]$viec) {
    $nut = New-Object Windows.Forms.Button -Property @{Text = $chu; Location = "$x, 236"; Size = "$rong, 40"; FlatStyle = 'Flat'}
    $nut.Add_Click($viec)
    $form.Controls.Add($nut)
    $nut
}

$oCach = Add-O 'Cách đăng' (New-Object Windows.Forms.ComboBox -Property @{DropDownStyle = 'DropDownList'}) 20 16 720
[void]$oCach.Items.AddRange(@('FTPS (FTP bảo mật)', 'FTPS, bỏ qua chứng chỉ'))
$oCach.SelectedIndex = $cauHinh.Cach
$oMay = Add-O 'Máy chủ FTP (tên hoặc IP)' (New-Object Windows.Forms.TextBox -Property @{Text = $cauHinh.May}) 20 84 230
$oTen = Add-O 'Tài khoản FTP' (New-Object Windows.Forms.TextBox) 265 84 230
$oMatKhau = Add-O 'Mật khẩu FTP' (New-Object Windows.Forms.TextBox -Property @{UseSystemPasswordChar = $true}) 510 84 230
if ($cauHinh.TaiKhoan) {
    $oTen.Text = $cauHinh.TaiKhoan.UserName
    $form.Controls[$form.Controls.IndexOf($oMatKhau) - 1].Text = 'Mật khẩu (đã lưu, trống là giữ)'
}
$oThuMuc = Add-O 'Thư mục trên hosting (nơi đặt API)' (New-Object Windows.Forms.TextBox -Property @{Text = "/$($cauHinh.ThuMuc)"}) 20 152 475

$nutLuu = Add-Nut 'Lưu' 20 70 { Invoke-Nut { Save-CauHinh; 'Đã lưu.' } }
$nutThu = Add-Nut 'Kiểm tra kết nối' 100 150 { Invoke-Nut { Save-CauHinh; Show-TrangThai 'Đang kiểm tra...'; if (Test-Hosting) { 'Kết nối được, thư mục đang có máy chủ App Shoppe.' } else { 'Kết nối được. Thư mục này chưa có máy chủ App Shoppe.' } } }
$nutDang = Add-Nut 'Đăng lên hosting' 260 160 { Invoke-Nut { Save-CauHinh; Send-Code } }
$nutDang.BackColor = '#2E6B4A'
$nutDang.ForeColor = 'White'
$nhan = New-Object Windows.Forms.Label -Property @{Location = '435, 246'; Size = '305, 24'}
$form.Controls.Add($nhan)
Show-LanCuoi

if ($MyInvocation.InvocationName -ne '.') { [void]$form.ShowDialog() }
