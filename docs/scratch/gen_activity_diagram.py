"""Sinh Activity Diagram Booking Flow, một trang A3 dọc, có nhánh thử lại."""

from pathlib import Path
from math import hypot

from reportlab.lib import colors
from reportlab.lib.pagesizes import A3
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas

FONT_DIR = Path('C:/Windows/Fonts')
for regular, bold in [('Arial.ttf', 'Arialbd.ttf'), ('segoeui.ttf', 'segoeuib.ttf')]:
    if (FONT_DIR / regular).exists() and (FONT_DIR / bold).exists():
        pdfmetrics.registerFont(TTFont('DiagReg', str(FONT_DIR / regular)))
        pdfmetrics.registerFont(TTFont('DiagBold', str(FONT_DIR / bold)))
        break
else:
    raise RuntimeError('Cần font Arial hoặc Segoe UI để hiển thị tiếng Việt.')

OUT = Path(__file__).resolve().parent.parent / 'uml-activity-booking.pdf'
PW, PH = A3
INK = colors.HexColor('#2C3E50')
LANES = [colors.HexColor(v) for v in ['#D6E4F0', '#D5F5E3', '#FAD7A0']]
ERROR = colors.HexColor('#FDEDEC')
DECISION = colors.HexColor('#FEF9E7')
LEFT, RIGHT = 18 * mm, PW - 18 * mm
LANE_W = (RIGHT - LEFT) / 3
GX, SX, TX = [LEFT + (i + .5) * LANE_W for i in range(3)]
NW, NH, DW, DH = 50 * mm, 12 * mm, 44 * mm, 14 * mm


def yy(top_mm):
    return PH - top_mm * mm


def text(c, x, y, lines, fs=8, bold=False):
    font = 'DiagBold' if bold else 'DiagReg'
    c.setFont(font, fs)
    c.setFillColor(INK)
    for i, line in enumerate(lines):
        assert pdfmetrics.stringWidth(line, font, fs) < NW - 8
        c.drawCentredString(x, y + (len(lines) - 1) * (fs + 2) / 2 - i * (fs + 2) - fs * .35, line)


def box(c, x, top, lines, bg=colors.white, bold=False, h=NH):
    y = yy(top)
    assert LEFT <= x - NW / 2 and x + NW / 2 <= RIGHT
    assert yy(400) <= y - h / 2 and y + h / 2 <= yy(28)
    c.setFillColor(bg)
    c.setStrokeColor(INK)
    c.roundRect(x - NW / 2, y - h / 2, NW, h, 5, fill=1, stroke=1)
    text(c, x, y, lines, bold=bold)


def decision(c, x, top, lines=None, small=False):
    y = yy(top)
    w, h = (4 * mm, 4 * mm) if small else (DW, DH)
    c.setFillColor(DECISION)
    c.setStrokeColor(INK)
    p = c.beginPath()
    p.moveTo(x, y + h / 2)
    for px, py in [(x + w / 2, y), (x, y - h / 2), (x - w / 2, y)]:
        p.lineTo(px, py)
    p.close()
    c.drawPath(p, fill=1, stroke=1)
    if lines:
        text(c, x, y, lines, fs=7.5)


def flow(c, points, label=None, label_at=None):
    """Đầu mũi tên luôn theo hướng đoạn cuối, kể cả nhánh đi sang trái."""
    points = [(x, yy(t)) for x, t in points]
    assert all(LEFT <= x <= RIGHT and yy(400) <= y <= yy(28) for x, y in points)
    c.setStrokeColor(INK)
    c.setLineWidth(.8)
    for a, b in zip(points, points[1:]):
        c.line(*a, *b)
    (x1, y1), (x2, y2) = points[-2:]
    length = hypot(x2 - x1, y2 - y1)
    assert length > 0
    ux, uy = (x2 - x1) / length, (y2 - y1) / length
    c.setFillColor(INK)
    p = c.beginPath()
    p.moveTo(x2, y2)
    p.lineTo(x2 - 4 * ux + 2 * uy, y2 - 4 * uy - 2 * ux)
    p.lineTo(x2 - 4 * ux - 2 * uy, y2 - 4 * uy + 2 * ux)
    p.close()
    c.drawPath(p, fill=1, stroke=0)
    if label:
        x, t = label_at
        c.setFont('DiagReg', 7)
        c.drawCentredString(x, yy(t), label)


def terminal(c, x, top, start=False):
    y, r = yy(top), 3 * mm
    c.setStrokeColor(INK)
    c.setFillColor(INK if start else colors.white)
    c.circle(x, y, r, fill=1, stroke=1)
    if not start:
        c.setFillColor(INK)
        c.circle(x, y, r * .6, fill=1, stroke=0)


def draw(c):
    c.setTitle('Activity Diagram - Booking Flow (Guest Portal)')
    c.setAuthor('Nhóm Copy-Paste')
    c.setFillColor(INK)
    c.setFont('DiagBold', 14)
    c.drawCentredString(PW / 2, yy(12), 'Activity Diagram - Booking Flow (Guest Portal)')
    c.setFont('DiagReg', 8)
    c.drawCentredString(PW / 2, yy(18), 'Hotel Reservation & Guest Service Management Platform | Nhóm Copy-Paste')
    c.drawCentredString(PW / 2, yy(23), 'Luồng minh họa: Guest đã đăng nhập; đặt nhiều phòng và xác nhận cọc, chưa thực hiện check-in.')
    for i, label in enumerate(['Guest', 'Hệ thống', 'Staff (Lễ tân)']):
        x = LEFT + i * LANE_W
        c.setStrokeColor(INK)
        c.setFillColor(LANES[i])
        c.rect(x, yy(400), LANE_W, yy(28) - yy(400), fill=1, stroke=1)
        c.setFillColor(INK)
        c.rect(x, yy(37), LANE_W, 9 * mm, fill=1, stroke=0)
        c.setFillColor(colors.white)
        c.setFont('DiagBold', 10)
        c.drawCentredString(x + LANE_W / 2, yy(34), label)

    terminal(c, GX, 43, start=True)
    decision(c, GX, 51, small=True)
    box(c, GX, 63, ['Nhập tiêu chí tìm phòng', '(ngày đến, ngày đi, loại phòng)'])
    decision(c, SX, 84, ['Ngày hợp lệ?'])
    box(c, SX, 105, ['GET /rooms/available', 'check_in_date, check_out_date'])
    decision(c, SX, 126, ['Còn phòng', 'phù hợp?'])
    box(c, GX, 147, ['Chọn ít nhất một phòng', 'từ danh sách'])
    decision(c, GX, 159, small=True)
    box(c, GX, 171, ['Điền thông tin liên hệ', '(họ tên, số điện thoại)'])
    decision(c, SX, 192, ['Thông tin', 'hợp lệ?'])
    box(c, SX, 215, ['POST /bookings', 'Transaction + lockForUpdate', 'Kiểm tra lại trùng lịch'], bold=True, h=15 * mm)
    decision(c, SX, 239, ['Tất cả phòng', 'còn trống?'])
    box(c, SX, 263, ['Tạo Booking (confirmed)', '+ BookingRooms + RoomNights', 'Sinh booking_code; commit'], bold=True, h=15 * mm)
    box(c, GX, 286, ['Nhận booking_code', 'Xem bảng kê / trạng thái cọc'])
    decision(c, SX, 307, ['Yêu cầu cọc?', 'deposit_amount > 0'])
    box(c, TX, 329, ['Staff xác nhận đã thu cọc', 'POST /staff/bookings/{id}/deposit'], h=14 * mm)
    box(c, SX, 351, ['Lưu deposit_received_at', 'Xác nhận cọc thành công'])
    decision(c, SX, 366, small=True)
    box(c, SX, 379, ['Đáp ứng điều kiện về cọc', 'để tiếp tục thủ tục check-in'], bg=LANES[1])
    terminal(c, SX, 394)

    # Nhánh chính; nối tại biên hộp để đường không xuyên qua chữ.
    flow(c, [(GX, 46), (GX, 49)])
    flow(c, [(GX, 53), (GX, 57)])
    flow(c, [(GX, 69), (GX, 73), (SX, 73), (SX, 77)])
    flow(c, [(SX, 91), (SX, 99)], '[Hợp lệ]', (SX + 13 * mm, 96))
    flow(c, [(SX, 111), (SX, 119)])
    flow(c, [(SX, 133), (SX, 137), (GX, 137), (GX, 141)], '[Còn phòng]', (SX - 15 * mm, 142))
    flow(c, [(GX, 153), (GX, 157)])
    flow(c, [(GX, 161), (GX, 165)])
    flow(c, [(GX, 177), (GX, 181), (SX, 181), (SX, 185)])
    flow(c, [(SX, 199), (SX, 207.5)], '[Hợp lệ]', (SX + 13 * mm, 204))
    flow(c, [(SX, 222.5), (SX, 232)])
    flow(c, [(SX, 246), (SX, 255.5)], '[Còn trống]', (SX + 15 * mm, 251))
    flow(c, [(SX, 270.5), (SX, 275), (GX, 275), (GX, 280)])
    flow(c, [(GX, 292), (GX, 296), (SX, 296), (SX, 300)])
    flow(c, [(SX + DW / 2, 307), (TX, 307), (TX, 322)], '[Cần cọc]', ((SX + DW / 2 + TX) / 2, 304))
    flow(c, [(TX, 336), (TX, 340), (SX, 340), (SX, 345)])
    flow(c, [(SX, 357), (SX, 364)])
    # Bypass ở bên trái lane Hệ thống, không giao với nhánh Staff.
    bypass = LEFT + LANE_W + 7 * mm
    flow(c, [(SX - DW / 2, 307), (bypass, 307), (bypass, 366), (SX - 2 * mm, 366)], '[Không cần cọc]', (bypass, 317))
    flow(c, [(SX, 368), (SX, 373)])
    flow(c, [(SX, 385), (SX, 391)])

    # Các lỗi tìm kiếm quay về cùng điểm merge trước bước nhập tiêu chí.
    for top, lines, label, rail in [
        (84, ['Hiển thị lỗi ngày', 'Yêu cầu nhập lại'], '[Không hợp lệ]', 22),
        (126, ['Thông báo hết phòng', 'Thử tiêu chí khác'], '[Hết phòng]', 26),
        (239, ['HTTP 409: phòng vừa hết chỗ', 'Cả lượt đặt bị từ chối'], '[Trùng lịch]', 30),
    ]:
        box(c, GX, top, lines, bg=ERROR)
        flow(c, [(SX - DW / 2, top), (GX + NW / 2, top)], label, ((SX - DW / 2 + GX + NW / 2) / 2, top - 2))
        flow(c, [(GX - NW / 2, top), (rail * mm, top), (rail * mm, 51), (GX - 2 * mm, 51)])
    box(c, GX, 192, ['Hiển thị lỗi thông tin', 'Yêu cầu điền lại'], bg=ERROR)
    flow(c, [(SX - DW / 2, 192), (GX + NW / 2, 192)], '[Không hợp lệ]', ((SX - DW / 2 + GX + NW / 2) / 2, 190))
    flow(c, [(GX - NW / 2, 192), (34 * mm, 192), (34 * mm, 159), (GX - 2 * mm, 159)])

    c.setFont('DiagReg', 7)
    c.setFillColor(INK)
    c.drawString(LEFT, yy(406), 'Hình thoi: quyết định / hợp nhất luồng | Hộp hồng: lỗi và đường quay lại | Vòng tròn kép: kết thúc')
    c.drawString(LEFT, yy(412), 'Lưu ý: xác nhận cọc ghi nhận đã thu tiền; check-in còn kiểm tra trạng thái booking và phòng.')


if __name__ == '__main__':
    c = canvas.Canvas(str(OUT), pagesize=A3)
    draw(c)
    c.save()
    print(f'Created: {OUT}')
