#!/usr/bin/env python3
"""Draws the app icons (the letter alef-madda with a saffron bookmark ribbon) with the standard library only.
Usage: python tools/make-icons.py   -> writes public/assets/icons/*.png"""
import math, os, struct, zlib

INK, LEAF, SAFFRON = (22, 38, 58), (255, 252, 245), (233, 165, 58)
SS = 4  # samples per pixel and axis


def segment(x, y, ax, ay, bx, by):
    dx, dy = bx - ax, by - ay
    t = max(0.0, min(1.0, ((x - ax) * dx + (y - ay) * dy) / (dx * dx + dy * dy)))
    return math.hypot(x - ax - t * dx, y - ay - t * dy)


MADDA = [(0.34 + 0.32 * i / 24, 0.285 - 0.035 * math.sin(2 * math.pi * i / 24)) for i in range(25)]


def colour(x, y, rounded):
    """Colour at (x, y) in the unit square; None is transparent."""
    if rounded:
        r = 0.22
        cx, cy = min(max(x, r), 1 - r), min(max(y, r), 1 - r)
        if math.hypot(x - cx, y - cy) > r:
            return None
    if segment(x, y, 0.5, 0.42, 0.5, 0.76) <= 0.05:
        return LEAF
    if any(segment(x, y, *MADDA[i], *MADDA[i + 1]) <= 0.026 for i in range(24)):
        return LEAF
    # ribbon hanging from the top edge, with a notch at the bottom
    if 0.19 <= x <= 0.31 and y <= 0.44 - 0.07 * (1 - abs(x - 0.25) / 0.06):
        return SAFFRON
    return INK


def png(size, rounded, shrink):
    rows = bytearray()
    for py in range(size):
        rows.append(0)
        for px in range(size):
            total, hits = [0, 0, 0], 0
            for sy in range(SS):
                for sx in range(SS):
                    x, y = (px + (sx + 0.5) / SS) / size, (py + (sy + 0.5) / SS) / size
                    if shrink != 1:  # maskable: keep the drawing inside the safe circle; the ribbon still reaches the top
                        mx, my = 0.5 + (x - 0.5) / shrink, 0.5 + (y - 0.5) / shrink
                        if my < 0 and 0.19 <= mx <= 0.31:
                            my = 0.0
                        c = colour(mx, my, False)
                    else:
                        c = colour(x, y, rounded)
                    if c is not None:
                        hits += 1
                        total = [a + b for a, b in zip(total, c)]
            rows += bytes([round(v / hits) for v in total] if hits else [0, 0, 0]) + bytes([round(255 * hits / SS ** 2)])

    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', size, size, 8, 6, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(bytes(rows), 9)) + chunk(b'IEND', b''))


if __name__ == '__main__':
    out = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'public', 'assets', 'icons')
    os.makedirs(out, exist_ok=True)
    for name, size, rounded, shrink in (('icon-192.png', 192, True, 1), ('icon-512.png', 512, True, 1),
                                        ('maskable-512.png', 512, False, 0.8), ('apple-touch-180.png', 180, False, 1)):
        with open(os.path.join(out, name), 'wb') as f:
            f.write(png(size, rounded, shrink))
        print(name)
