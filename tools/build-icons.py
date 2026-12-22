#!/usr/bin/env python3
"""Draw the W3PIE Newsletter icons, in the same style as W3PIE Games.

Writes assets/icon/icon.svg (full color), icon-128x128.png and
icon-256x256.png for the WordPress Updates screen.

Needs cairosvg (python3 -m pip install cairosvg). Run from the repo root.
"""
import math
import os

import cairosvg

OUT = os.path.join(os.path.dirname(__file__), '..', 'assets', 'icon')

NAVY_TOP = '#123d6e'
NAVY_BOTTOM = '#0a2442'
PAPER = '#f6f0e1'
INK = '#0a2442'
GREY = '#9aa7b8'
AMBER = '#f5b301'
TEAL = '#3fd0c9'


def arc_band(cx, cy, r_in, r_out, a0, a1):
	"""A filled ring segment between angles a0 and a1 (degrees, 0 = right, clockwise)."""
	def pt(r, a):
		t = math.radians(a)
		return cx + r * math.cos(t), cy + r * math.sin(t)
	x0, y0 = pt(r_out, a0)
	x1, y1 = pt(r_out, a1)
	x2, y2 = pt(r_in, a1)
	x3, y3 = pt(r_in, a0)
	return (f'M{x0:.2f} {y0:.2f}A{r_out} {r_out} 0 0 1 {x1:.2f} {y1:.2f}'
			f'L{x2:.2f} {y2:.2f}A{r_in} {r_in} 0 0 0 {x3:.2f} {y3:.2f}Z')


def icon_svg():
	parts = [
		'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256" width="256" height="256">',
		f'<defs><linearGradient id="bg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="{NAVY_TOP}"/>'
		f'<stop offset="1" stop-color="{NAVY_BOTTOM}"/></linearGradient></defs>',
		'<rect width="256" height="256" rx="52" fill="url(#bg)"/>',
	]
	# Radio waves around the antenna tip.
	cx, cy = 182, 52
	for r_in, r_out in ((22, 31), (40, 49)):
		parts.append(f'<path d="{arc_band(cx, cy, r_in, r_out, -40, 40)}" fill="{TEAL}"/>')
		parts.append(f'<path d="{arc_band(cx, cy, r_in, r_out, 140, 220)}" fill="{TEAL}"/>')
	# The newspaper page.
	parts.append(f'<rect x="38" y="86" width="150" height="138" rx="8" fill="{PAPER}"/>')
	parts.append(f'<text x="113" y="121" text-anchor="middle" font-family="DejaVu Serif, Georgia, serif" font-weight="700" font-size="27" fill="{INK}">W3PIE</text>')
	parts.append(f'<rect x="52" y="131" width="122" height="4" rx="2" fill="{INK}"/>')
	# A picture block and lines of text in two columns.
	parts.append(f'<rect x="52" y="145" width="52" height="34" rx="3" fill="{TEAL}"/>')
	for y in (147, 158, 169, 189, 200, 211):
		parts.append(f'<rect x="114" y="{y}" width="60" height="5" rx="2.5" fill="{GREY}"/>')
	for y in (189, 200, 211):
		parts.append(f'<rect x="52" y="{y}" width="52" height="5" rx="2.5" fill="{GREY}"/>')
	# The antenna standing on the page.
	parts.append(f'<rect x="178" y="{cy}" width="8" height="86" rx="3" fill="{AMBER}"/>')
	parts.append(f'<path d="M164 138L182 102L200 138Z" fill="{AMBER}"/>')
	parts.append(f'<circle cx="{cx}" cy="{cy}" r="10" fill="{AMBER}"/>')
	parts.append('</svg>')
	return ''.join(parts)


def main():
	os.makedirs(OUT, exist_ok=True)
	svg = icon_svg()
	with open(os.path.join(OUT, 'icon.svg'), 'w') as f:
		f.write(svg)
	for size in (128, 256):
		cairosvg.svg2png(bytestring=svg.encode(), write_to=os.path.join(OUT, f'icon-{size}x{size}.png'), output_width=size, output_height=size)
	print('icons written')


if __name__ == '__main__':
	main()
