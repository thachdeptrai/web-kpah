# Player Center (Giftcode, Thông báo, Đơn nạp, Bảo mật)

## Triển khai
Sau khi cập nhật mã nguồn trên Windows/XAMPP, **sao lưu database trước**, sau đó chạy `database/user_center.sql` qua Navicat hoặc mysql. Script tạo ba bảng thông báo/bảo mật **trực tiếp trong `kpah_points`**, không phải `kpah`; nếu bảng đã tồn tại sẽ giữ dữ liệu. Script là các lệnh CREATE TABLE IF NOT EXISTS có chỉ rõ `kpah_points`, không sửa bảng game MyISAM. Nếu chưa chạy migration, trang thông báo và lịch sử bảo mật sẽ hiển thị trạng thái chưa sẵn sàng.

## Trang người chơi
- `/giftcode-cua-toi`: lịch sử thực từ `giftcode_log`, lọc theo bảng `tob_web_info_char` với `userid` của phiên đang đăng nhập. Game hiện không lưu timestamp trong log.
- `/thong-bao`: thông báo ghi trong `kp_user_notifications`, giữ thông báo chưa đọc nổi bật khi người chơi đang xem hộp thư; tự đánh dấu khi rời trang bằng CSRF-protected POST (liên kết cùng tab chờ lưu, đóng/tải lại trang gửi best-effort); giữ nút đánh dấu thủ công nếu JavaScript không hoạt động. Chỉ cập nhật thông báo của người chơi hiện tại đến ID mới nhất được tải; thông báo phát sinh sau đó không bị đánh dấu nhầm.
- `/theo-doi-don-nap`: tổng hợp các đơn thẻ thuộc file history hiện có và đơn PayOS từ `kp_bank_orders` có `user_id` tương ứng. Trạng thái là ảnh chụp từ dữ liệu, không tự động xác nhận thanh toán. Không hiển thị PIN/serial/URL checkout.
- `/lich-su-bao-mat`: đăng nhập website thành công và đổi mật khẩu trong 7 ngày gần nhất (tối đa 50 sự kiện hiển thị). Không ghi lại mật khẩu, OTP, session ID hay IP đầy đủ.
- UI Toast góc phải: `window.kpToast('success'|'error', 'Tiêu đề', 'Lý do')`; chỉ sử dụng `textContent`, không render HTML tùy ý.

## Phạm vi thông báo
Phiên bản này tạo thông báo bảo mật khi **đổi mật khẩu thành công**. Không suy diễn hoặc tự tạo thông báo các đơn nạp từ lịch sử cũ. Các pipeline thanh toán tương lai có thể gọi `kp_center_notify` tại chính bước xác minh trạng thái server-side, không gọi khi chỉ có URL callback hoặc khi đơn còn chờ.

## Dọn lịch sử bảo mật
- Giữ cửa sổ 7 ngày liên tục theo thời gian MySQL: chỉ xóa bản ghi có `created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)` trong `kp_user_security_events`.
- Dọn theo lô tối đa 5.000 bản ghi, tối đa một lượt mỗi 5 phút theo cơ chế khóa file dùng chung. Tự chạy khi ghi sự kiện, mở lịch sử hoặc khi tác vụ CLI `tools/payos_cleanup.php` đã được lên lịch trên VPS chạy. Nếu không có lưu lượng và chưa bật tác vụ CLI, dữ liệu vật lý được dọn ở lần hoạt động sau; giao diện luôn lọc 7 ngày.
- Không cần migration, không đụng thông báo, nhật ký Admin, nạp tiền hay tài khoản game.

## Giới hạn
- Các đăng nhập game/Java và sự kiện trước lúc chạy migration sẽ không xuất hiện trong lịch sử website.
- Việc lưu security log là best-effort (không khiến đăng nhập hoặc đổi mật khẩu bị khóa nếu bảng nhật ký tạm lỗi).
- Do dữ liệu người dùng nhạy cảm, tất cả trang yêu cầu session đã xác minh và truy vấn có tham số ràng buộc theo account ID.
- Người dùng có thể nhìn thấy thông báo tại góc phải cho các luồng đã tích hợp. Tính năng toàn bộ admin và callback thanh toán cần bổ sung từng thao tác, không được tự quảng cáo là đã đồng bộ toàn hệ thống.

## Cache dạng file
- `storage/topup/topnap-card-cache.json` và `storage/topup/tsr-fees-v5-<hash>.json`: xóa khi thời điểm sửa file cũ hơn 7 ngày; TTL sử dụng cache hiện tại không thay đổi.
- Kiểm tra tối đa mỗi 5 phút từ bootstrap website và tác vụ CLI bảo trì đã có. Nếu VPS không chạy PHP thì việc dọn thực hiện khi hoạt động trở lại.
- Giữ nguyên cơ chế GC rate-limit 2 ngày. Không xóa session PHP, TOTP replay, file lock, cấu hình, giftcode catalog, game download, đơn nạp thẻ, nhật ký ví VNĐ hoặc giao dịch chưa đối soát. Chỉ dọn file theo danh sách cho phép, không quét đệ quy storage.
