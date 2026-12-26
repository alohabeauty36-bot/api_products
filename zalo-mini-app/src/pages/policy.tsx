import { CallStore, loadStore, Row, Screen, useLoad } from "../ui";

export function PolicyPage() {
  const { data: store } = useLoad(loadStore);
  return (
    <Screen title="Chính sách" back>
      <section>
        <h2>Đơn vị bán hàng</h2>
        <Row label="Tên">{import.meta.env.VITE_DON_VI}</Row>
        <Row label="Địa chỉ">{import.meta.env.VITE_DIA_CHI}</Row>
        {store?.phone && <CallStore phone={store.phone} />}
      </section>
      <section>
        <h2>Đặt hàng và giao hàng</h2>
        <p>Sau khi bạn đặt, cửa hàng gọi xác nhận rồi mới giao. Phí giao hàng hiện trước khi bạn bấm Đặt hàng.</p>
        <p>Bạn trả tiền khi nhận hàng, hoặc chuyển khoản theo thông tin trong đơn nếu cửa hàng có mở cách này.</p>
      </section>
      <section>
        <h2>Đổi, hủy, hoàn tiền</h2>
        <p>Muốn đổi, hủy đơn hoặc báo hàng lỗi, bạn gọi số điện thoại của cửa hàng và đọc mã đơn. Cửa hàng thỏa thuận cách xử lý và hoàn tiền trực tiếp với bạn.</p>
      </section>
      <section>
        <h2>Bảo vệ thông tin cá nhân</h2>
        <p>Cửa hàng lưu mã tài khoản Zalo của bạn trong ứng dụng này, tên, số điện thoại, địa chỉ, ghi chú và nội dung đơn hàng.</p>
        <p>Thông tin dùng để giao hàng, liên hệ về đơn và tính điểm. Cửa hàng chỉ đưa tên, số điện thoại, địa chỉ cho bên giao hàng.</p>
        <p>Muốn xem, sửa hoặc xóa thông tin, bạn gọi số điện thoại của cửa hàng.</p>
      </section>
    </Screen>
  );
}
