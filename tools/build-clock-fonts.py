#!/usr/bin/env python3
"""Builds the clock fonts of the study room into public/assets/fonts/clock/ (needs fontTools; not used at runtime).

Every font holds only 0-9 and the colon. "mono" and "bold" are subsets of DejaVu (renamed, as its licence asks).
"round", "narrow" and "segment" are drawn here from scratch and released as CC0.

    python tools/build-clock-fonts.py <folder with DejaVuSansMono.ttf, DejaVuSans-Bold.ttf and LICENSE_DEJAVU>
"""
import math
import shutil
import sys
from pathlib import Path

from fontTools import subset
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.ttLib import TTFont

OUT = Path(__file__).resolve().parent.parent / 'public' / 'assets' / 'fonts' / 'clock'
TEXT = '0123456789:'
NAMES = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'colon']


def rename(font, family):
    for record in font['name'].names:
        if record.nameID in (1, 4, 16):
            record.string = family
        elif record.nameID == 6:
            record.string = family.replace(' ', '')
        elif record.nameID == 3:
            record.string = family + ' 1'


def from_dejavu(source, family, target):
    options = subset.Options(layout_features=[], hinting=False, name_IDs=['*'], notdef_outline=True)
    font = TTFont(source, recalcTimestamp=False)
    cutter = subset.Subsetter(options)
    cutter.populate(text=TEXT)
    cutter.subset(font)
    rename(font, family)
    font.save(OUT / target)


def arc(cx, cy, rx, ry, start, end):
    steps = max(6, int(abs(end - start) / 10))
    angles = [math.radians(start + (end - start) * i / steps) for i in range(steps + 1)]
    return [(cx + rx * math.cos(a), cy + ry * math.sin(a)) for a in angles]


# the middle line of each stroke, in a box 360 wide and 700 high
SIX = [arc(180, 220, 180, 220, 180, -180), arc(330, 220, 330, 480, 180, 100)]
LINES = {
    'zero': [arc(180, 520, 180, 180, 180, 0) + arc(180, 180, 180, 180, 0, -180) + [(0, 520)]],
    'one': [[(60, 560), (220, 700), (220, 0)]],
    'two': [arc(180, 520, 180, 180, 165, -35) + [(0, 0), (360, 0)]],
    'three': [arc(180, 530, 165, 170, 150, -90), arc(180, 180, 180, 180, 90, -150)],
    'four': [[(270, 0), (270, 700), (0, 210), (360, 210)]],
    'five': [[(330, 700), (40, 700), (25, 390)] + arc(180, 220, 180, 220, 130, -145)],
    'six': SIX,
    'seven': [[(0, 700), (360, 700), (120, 0)]],
    'eight': [arc(180, 530, 150, 170, 90, -270), arc(180, 180, 180, 180, 90, -270)],
    'nine': [[(360 - x, 700 - y) for x, y in line] for line in SIX],
}


def polygon(pen, points):
    pen.moveTo((round(points[0][0]), round(points[0][1])))
    for x, y in points[1:]:
        pen.lineTo((round(x), round(y)))
    pen.closePath()


def disc(pen, x, y, r):
    polygon(pen, arc(x, y, r, r, 360, 10))   # clockwise, like every other contour, so overlaps stay filled


def stroked(name, narrow, radius, side):
    """A digit drawn with a round pen."""
    pen = TTGlyphPen(None)
    advance = round(360 * narrow + 2 * radius + 2 * side)
    height = (730 - 2 * radius) / 700
    for line in LINES[name]:
        points = [(side + radius + x * narrow, radius + y * height) for x, y in line]
        for (x0, y0), (x1, y1) in zip(points, points[1:]):
            length = math.hypot(x1 - x0, y1 - y0)
            if length < 1:
                continue
            nx, ny = -(y1 - y0) / length * radius, (x1 - x0) / length * radius
            polygon(pen, [(x0 + nx, y0 + ny), (x1 + nx, y1 + ny), (x1 - nx, y1 - ny), (x0 - nx, y0 - ny)])
        for x, y in points:
            disc(pen, x, y, radius)
    return pen.glyph(), advance


SEGMENTS = {'zero': 'abcdef', 'one': 'bc', 'two': 'abged', 'three': 'abgcd', 'four': 'fgbc', 'five': 'afgcd',
            'six': 'afgedc', 'seven': 'abc', 'eight': 'abcdefg', 'nine': 'abcdfg'}


def segment(name):
    """A seven-segment digit."""
    pen = TTGlyphPen(None)
    left, right, top, middle, bottom, t, gap = 100, 400, 685, 365, 45, 45, 9

    def across(y):
        a, b = left + gap, right - gap
        polygon(pen, [(a, y), (a + t, y + t), (b - t, y + t), (b, y), (b - t, y - t), (a + t, y - t)])

    def down(x, low, high):
        a, b = low + gap, high - gap
        polygon(pen, [(x, b), (x + t, b - t), (x + t, a + t), (x, a), (x - t, a + t), (x - t, b - t)])

    draw = {'a': lambda: across(top), 'g': lambda: across(middle), 'd': lambda: across(bottom),
            'f': lambda: down(left, middle, top), 'b': lambda: down(right, middle, top),
            'e': lambda: down(left, bottom, middle), 'c': lambda: down(right, bottom, middle)}
    for part in SEGMENTS[name]:
        draw[part]()
    return pen.glyph(), 500


def colon(advance, radius, square=False):
    pen = TTGlyphPen(None)
    x = advance / 2
    for y in (200, 520):
        if square:
            polygon(pen, [(x - radius, y + radius), (x + radius, y + radius), (x + radius, y - radius), (x - radius, y - radius)])
        else:
            disc(pen, x, y, radius)
    return pen.glyph(), advance


def drawn(family, target, digit, dots, em=1000):
    """A smaller em makes the same outlines larger on screen."""
    glyphs, widths = {'.notdef': TTGlyphPen(None).glyph()}, {'.notdef': 500}
    for name in NAMES:
        glyphs[name], widths[name] = dots if name == 'colon' else digit(name)
    builder = FontBuilder(em, isTTF=True)
    builder.setupGlyphOrder(['.notdef'] + NAMES)
    builder.setupCharacterMap({ord(c): n for c, n in zip(TEXT, NAMES)})
    builder.setupGlyf(glyphs)
    table = builder.font['glyf']
    for name in ['.notdef'] + NAMES:
        table[name].recalcBounds(table)
    builder.setupHorizontalMetrics({n: (w, getattr(table[n], 'xMin', 0)) for n, w in widths.items()})
    builder.setupHorizontalHeader(ascent=900, descent=-200)
    builder.setupNameTable({'familyName': family, 'styleName': 'Regular', 'copyright': 'CC0 1.0, drawn for AryaHub Learning'})
    builder.setupOS2(sTypoAscender=900, sTypoDescender=-200, usWinAscent=900, usWinDescent=200)
    builder.setupPost()
    builder.updateHead(created=0, modified=0)
    builder.font.recalcTimestamp = False
    builder.save(OUT / target)


def main():
    source = Path(sys.argv[1])
    OUT.mkdir(parents=True, exist_ok=True)
    from_dejavu(source / 'DejaVuSansMono.ttf', 'AH Clock Mono', 'mono.ttf')
    from_dejavu(source / 'DejaVuSans-Bold.ttf', 'AH Clock Bold', 'bold.ttf')
    shutil.copyfile(source / 'LICENSE_DEJAVU', OUT / 'LICENSE-DejaVu.txt')
    drawn('AH Clock Round', 'round.ttf', lambda n: stroked(n, 1.0, 62, 45), colon(240, 66))
    drawn('AH Clock Narrow', 'narrow.ttf', lambda n: stroked(n, 0.7, 29, 55), colon(190, 40), em=840)
    drawn('AH Clock Segment', 'segment.ttf', segment, colon(200, 45, square=True), em=840)
    (OUT / 'README.txt').write_bytes(
        b'Clock fonts (digits and colon only), built by tools/build-clock-fonts.py.\n'
        b'mono.ttf, bold.ttf: subsets of DejaVu, renamed; licence in LICENSE-DejaVu.txt.\n'
        b'round.ttf, narrow.ttf, segment.ttf: drawn for this project, CC0 1.0 (public domain).\n')


if __name__ == '__main__':
    main()
