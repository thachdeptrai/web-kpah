# Nạp thẻ tự động KPAH — Thesieure.com

- Bảng phí công khai: https://thesieure.com/doithecao (nhóm Thành viên).
- Merchant: https://thesieure.com/merchant/list (yêu cầu đăng nhập).
- API adapter: HTTPS POST https://thesieure.com/chargingws/v2.
- Callback: https://nghienkpah.io.vn/api/card-callback (GET, form POST hoặc JSON POST).

## Danh mục và báo giá

Danh mục nhà mạng và mệnh giá được lấy từ bảng phí công khai, cache 5 phút. Chỉ hiện các nhà mạng có nhãn xác định và mệnh giá có phí hợp lệ. Khi mất kết nối, có thể hiện báo giá cũ tối đa 30 phút kèm thời điểm cập nhật. API báo giá yêu cầu phiên người chơi hợp lệ; backend kiểm tra lại tổ hợp nhà mạng/mệnh giá trước khi gửi thẻ. Danh mục công khai không bảo đảm mọi Merchant được phép nhận mọi mệnh giá.

Nạp thẻ mới vào ví VNĐ; không dùng bảng gói quy đổi Lượng để giới hạn mệnh giá. Ví chỉ được cộng số thực nhận sau khi đối soát qua HTTPS với đối tác. Callback không tự cộng tiền. Không thay đổi SQL, bảng đổi Lượng hoặc nạp ngân hàng.

## Chuyển Merchant an toàn

Tài liệu Merchant chính thức chưa truy cập được nếu không đăng nhập. Endpoint công khai phản hồi JSON khi thiếu đầu vào; chữ ký, dạng phản hồi, callback và quyền Merchant vẫn phải xác minh bằng tài khoản Merchant trước khi mở nạp thật.

Cấu hình riêng tư trên VPS: config/topup.local.php, hoặc biến môi trường tương ứng.
- card_provider / KPAH_CARD_PROVIDER: thesieure, chỉ khi khóa thực sự thuộc Thesieure.com.
- card_sign_mode / KPAH_CARD_SIGN_MODE: code_serial (MD5 key + code + serial) hoặc sorted_fields (MD5 key + giá trị các trường code, command, partner_id, request_id, serial, telco theo thứ tự tên). Chọn sau khi đối chiếu tài liệu Merchant; không thử lại giao dịch charging với chữ ký khác.
- partner_id / KPAH_CARD_PARTNER_ID và partner_key / KPAH_CARD_PARTNER_KEY: khóa Merchant Thesieure, không commit.
- signing_secret / KPAH_TOPUP_SIGNING_SECRET: khóa nội bộ ổn định; không đổi khi còn đơn cần đối soát.

Nạp thật mặc định đóng nếu chưa xác nhận nhà cung cấp và kiểu chữ ký. Không gửi khóa hoặc PIN của nhà cung cấp cũ sang Thesieure. Đơn cũ không có nhãn provider=thesieure phải đối soát riêng với cổng cũ trước khi chuyển khóa; không gửi lại mã thẻ. Giữ nguyên dữ liệu storage/topup và lịch sử.

Kiểm thử staging với Merchant hợp lệ, callback đúng/sai chữ ký, callback lặp, sai mệnh giá và đối soát trước khi mở production. PHP cần curl, openssl, DOM, quyền ghi storage/topup và HTTPS. Không ghi PIN, serial hoặc Partner Key vào log.
