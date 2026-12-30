#!/usr/bin/env node
/**
 * Draws the iPhone/iPad web app icons from the Android launcher design.
 *
 * The Android launcher (android-app/app/src/main/res/drawable/ic_launcher_foreground.xml
 * on @color/brand_primary) and the Play icon (android-app/store-listing/src/icon.svg)
 * show a meeting board: a white calendar with a light band and two blocks on the
 * brand blue. This draws the same board, cropped like the Play icon to the 72-unit
 * area a launcher shows, into:
 *
 * - assets/participant-app-icon.svg: rounded corners, for pages and the manifest;
 * - assets/participant-app-icon-180.png, -192.png, -512.png: full-bleed opaque
 *   squares (RGB, no alpha). iOS rounds the Home Screen tile itself and fills
 *   transparent corners with black, and the glyph sits inside the maskable safe
 *   zone, so Android may crop the 192 and 512 to any shape.
 *
 * Only Node is needed: the board is rectangles and one rounded rectangle, so it is
 * rasterized here with 8x8 supersampling and written as a PNG with node:zlib. The
 * same inputs always give the same pixels; tests/web-app-icons.node-test.mjs checks
 * the committed files against renderIcon(). Run from anywhere:
 *
 *   node wordpress-plugin/clm-overseer-suite/bin/make-web-app-icons.mjs
 */

import { writeFileSync } from "node:fs";
import { deflateSync } from "node:zlib";
import { fileURLToPath } from "node:url";
import path from "node:path";

export const BRAND_BLUE = [0x0e, 0x4c, 0x8a];
const WHITE = [0xff, 0xff, 0xff];
const LIGHT = [0x9c, 0xcc, 0xf8];

export const PNG_SIZES = [180, 192, 512];

/*
 * The launcher glyph in its 108-unit viewport, scaled 0.72 about the centre, then
 * the visible 18..90 area stretched to the icon: x' = (54 + (x - 54) * 0.72 - 18) / 72.
 * As a fraction of the icon's side: x' = 0.01 * x - 0.04.
 */
const unit = (value) => 0.01 * value - 0.04;
const box = (x, y, width, height) => ({
	left: unit(x),
	top: unit(y),
	right: unit(x + width),
	bottom: unit(y + height),
});

// Painted in this order, each over the last.
const SHAPES = [
	// The white board, corner radius 5 units.
	{ ...box(26, 31, 56, 49), radius: 0.05, color: WHITE },
	// The light band across it.
	{ ...box(26, 42, 56, 11), radius: 0, color: LIGHT },
	// The two rings at the top and the two blocks, in the brand blue.
	{ ...box(38, 24, 6, 14), radius: 0, color: BRAND_BLUE },
	{ ...box(64, 24, 6, 14), radius: 0, color: BRAND_BLUE },
	{ ...box(37, 60, 12, 7), radius: 0, color: BRAND_BLUE },
	{ ...box(57, 60, 14, 7), radius: 0, color: BRAND_BLUE },
];

function inside(shape, x, y) {
	if (x < shape.left || x >= shape.right || y < shape.top || y >= shape.bottom) return false;
	const r = shape.radius;
	if (r <= 0) return true;
	const cx = x < shape.left + r ? shape.left + r : x > shape.right - r ? shape.right - r : x;
	const cy = y < shape.top + r ? shape.top + r : y > shape.bottom - r ? shape.bottom - r : y;
	const dx = x - cx;
	const dy = y - cy;
	return dx * dx + dy * dy <= r * r;
}

function colorAt(x, y) {
	let color = BRAND_BLUE;
	for (const shape of SHAPES) {
		if (inside(shape, x, y)) color = shape.color;
	}
	return color;
}

/** RGB bytes, row by row, of the full-bleed icon at size x size pixels. */
export function renderIcon(size) {
	const samples = 8;
	const pixels = new Uint8Array(size * size * 3);
	for (let row = 0; row < size; row += 1) {
		for (let column = 0; column < size; column += 1) {
			let red = 0;
			let green = 0;
			let blue = 0;
			for (let sy = 0; sy < samples; sy += 1) {
				for (let sx = 0; sx < samples; sx += 1) {
					const color = colorAt(
						(column + (sx + 0.5) / samples) / size,
						(row + (sy + 0.5) / samples) / size
					);
					red += color[0];
					green += color[1];
					blue += color[2];
				}
			}
			const count = samples * samples;
			const at = (row * size + column) * 3;
			pixels[at] = Math.round(red / count);
			pixels[at + 1] = Math.round(green / count);
			pixels[at + 2] = Math.round(blue / count);
		}
	}
	return pixels;
}

const CRC_TABLE = (() => {
	const table = new Uint32Array(256);
	for (let n = 0; n < 256; n += 1) {
		let c = n;
		for (let k = 0; k < 8; k += 1) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
		table[n] = c >>> 0;
	}
	return table;
})();

function crc32(bytes) {
	let c = 0xffffffff;
	for (const byte of bytes) c = CRC_TABLE[(c ^ byte) & 0xff] ^ (c >>> 8);
	return (c ^ 0xffffffff) >>> 0;
}

function chunk(type, data) {
	const out = Buffer.alloc(12 + data.length);
	out.writeUInt32BE(data.length, 0);
	out.write(type, 4, "ascii");
	Buffer.from(data).copy(out, 8);
	out.writeUInt32BE(crc32(out.subarray(4, 8 + data.length)), 8 + data.length);
	return out;
}

/** An 8-bit RGB PNG (no alpha, so every pixel is opaque) with no ancillary chunks. */
export function encodePng(size, pixels) {
	const header = Buffer.alloc(13);
	header.writeUInt32BE(size, 0);
	header.writeUInt32BE(size, 4);
	header[8] = 8; // bit depth
	header[9] = 2; // colour type: RGB
	const rows = Buffer.alloc(size * (size * 3 + 1));
	for (let row = 0; row < size; row += 1) {
		const at = row * (size * 3 + 1);
		rows[at] = 0; // filter: none
		Buffer.from(pixels.buffer, pixels.byteOffset + row * size * 3, size * 3).copy(rows, at + 1);
	}
	return Buffer.concat([
		Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
		chunk("IHDR", header),
		chunk("IDAT", deflateSync(rows, { level: 9 })),
		chunk("IEND", Buffer.alloc(0)),
	]);
}

const hex = (color) => `#${color.map((part) => part.toString(16).padStart(2, "0")).join("").toUpperCase()}`;
const px = (fraction) => String(Math.round(fraction * 512 * 100) / 100);

/** The SVG: the same board on a rounded square, for pages, the favicon and the manifest. */
export function iconSvg() {
	const shapes = SHAPES.map((shape) => {
		const radius = shape.radius > 0 ? ` rx="${px(shape.radius)}"` : "";
		return `  <rect x="${px(shape.left)}" y="${px(shape.top)}" width="${px(shape.right - shape.left)}" height="${px(shape.bottom - shape.top)}"${radius} fill="${hex(shape.color)}"/>`;
	});
	return [
		'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" role="img" aria-labelledby="title">',
		"  <title id=\"title\">Congregation Assistant</title>",
		"  <!-- Drawn by bin/make-web-app-icons.mjs from the Android launcher icon. -->",
		`  <rect width="512" height="512" rx="112" fill="${hex(BRAND_BLUE)}"/>`,
		...shapes,
		"</svg>",
		"",
	].join("\n");
}

export function iconFiles(assetsDirectory) {
	return {
		svg: path.join(assetsDirectory, "participant-app-icon.svg"),
		png: Object.fromEntries(PNG_SIZES.map((size) => [size, path.join(assetsDirectory, `participant-app-icon-${size}.png`)])),
	};
}

const self = fileURLToPath(import.meta.url);
if (process.argv[1] && path.resolve(process.argv[1]) === self) {
	const files = iconFiles(path.join(path.dirname(self), "..", "assets"));
	writeFileSync(files.svg, iconSvg());
	for (const size of PNG_SIZES) {
		writeFileSync(files.png[size], encodePng(size, renderIcon(size)));
	}
	console.log("Wrote participant-app-icon.svg and", PNG_SIZES.map((size) => `-${size}.png`).join(", "));
}
