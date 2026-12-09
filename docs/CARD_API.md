# Nạp thẻ tự động KPAH — Thesieure.com

Tài liệu: https://thesieure.com/tai-lieu-api?tab=charging

- API: POST https://thesieure.com/chargingws/v2 (application/x-www-form-urlencoded).
- Biểu phí Merchant: GET https://thesieure.com/chargingws/v2/getfee?partner_id=YOUR_PARTNER_ID.
- Callback: https://nghienkpah.io.vn/api/card-callback (GET, form POST hoặc JSON POST).

## Cấu hình riêng tư
Chỉ cần partner_id và partner_key của Thesieure.com trong config/topup.local.php (hoặc KPAH_CARD_PARTNER_ID và KPAH_CARD_PARTNER_KEY). Không dùng khóa của cổng cũ, không commit khóa. Không cần card_provider hoặc card_sign_mode.
Nếu Merchant bật IP whitelist, phải cho phép IP outbound của VPS. PHP cần cURL, OpenSSL và storage/topup có quyền ghi; ví VNĐ và database phải hoạt động.

## Chữ ký theo tài liệu
- charging: md5(partner_key . code . command . partner_id . request_id . serial . telco).
- check: md5(partner_key . command . partner_id . request_id). Không cần gửi PIN/serial.
- callback_sign: md5(partner_key . code . serial).

## Biểu phí và trạng thái
Danh mục lấy từ getfee theo Merchant, cache riêng 5 phút. Không dùng HTML làm nguồn xác thực mệnh giá cho nạp thật. Nếu refresh lỗi, chỉ hiển thị báo giá cache tối đa 30 phút và không gửi thẻ với báo giá cũ.
Chỉ cộng số tiền thực nhận amount khi check xác nhận status=1, request_id/nhà mạng/mệnh giá khớp. Callback không tự cộng tiền. Status 2 cần đối soát, 3 thẻ lỗi, 4 bảo trì, 99 chờ; 100–104 là lỗi request, không coi là thẻ sai. Không gửi lại thẻ đã tiếp nhận khi kết quả chưa rõ.
Đơn mới nhận VNĐ vào ví; không đổi SQL, gói Lượng hay nạp ngân hàng.

## Chuyển cổng
Đơn cũ không có provider=thesieure cần đối soát riêng, không gửi PIN sang cổng mới. Giữ dữ liệu storage/topup, signing_secret ổn định và sao lưu trước khi thay Merchant. Nếu khóa mã hóa nội bộ được dẫn xuất từ Partner Key cũ, đổi key có thể ảnh hưởng việc giải mã hoặc kiểm tra trùng thẻ của đơn cũ.
Chưa thử giao dịch thực với Merchant production. Không đưa PIN, serial, Partner Key vào log.
