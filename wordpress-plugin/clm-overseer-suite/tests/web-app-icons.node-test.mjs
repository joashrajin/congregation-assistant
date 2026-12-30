/**
 * The iPhone/iPad web app icons: the Android launcher's meeting board, drawn by
 * bin/make-web-app-icons.mjs, as full-bleed opaque PNGs (iOS fills transparent
 * corners with black) and a maskable manifest entry.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { inflateSync } from 'node:zlib';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

import {
	BRAND_BLUE,
	PNG_SIZES,
	iconFiles,
	iconSvg,
	renderIcon,
} from '../bin/make-web-app-icons.mjs';

const pluginDirectory = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repositoryDirectory = path.join(pluginDirectory, '..', '..');
const files = iconFiles(path.join(pluginDirectory, 'assets'));

/** The header and pixels of an 8-bit PNG without interlacing. */
function decodePng(bytes) {
	assert.deepEqual([...bytes.subarray(0, 8)], [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
	let offset = 8;
	let header = null;
	const data = [];
	while (offset < bytes.length) {
		const length = bytes.readUInt32BE(offset);
		const type = bytes.toString('ascii', offset + 4, offset + 8);
		const body = bytes.subarray(offset + 8, offset + 8 + length);
		if (type === 'IHDR') {
			header = {
				width: body.readUInt32BE(0),
				height: body.readUInt32BE(4),
				bitDepth: body[8],
				colorType: body[9],
				interlace: body[12],
			};
		} else if (type === 'IDAT') {
			data.push(body);
		}
		offset += 12 + length;
	}
	assert.ok(header, 'The PNG has no IHDR chunk.');
	const channels = { 2: 3, 6: 4 }[header.colorType];
	assert.ok(channels, `Unexpected PNG colour type ${header.colorType}.`);
	const raw = inflateSync(Buffer.concat(data));
	const stride = header.width * channels;
	const pixels = Buffer.alloc(header.height * stride);
	for (let row = 0; row < header.height; row += 1) {
		const filter = raw[row * (stride + 1)];
		const line = raw.subarray(row * (stride + 1) + 1, (row + 1) * (stride + 1));
		for (let i = 0; i < stride; i += 1) {
			const left = i >= channels ? pixels[row * stride + i - channels] : 0;
			const up = row > 0 ? pixels[(row - 1) * stride + i] : 0;
			const upLeft = row > 0 && i >= channels ? pixels[(row - 1) * stride + i - channels] : 0;
			let value = line[i];
			if (filter === 1) value += left;
			else if (filter === 2) value += up;
			else if (filter === 3) value += Math.floor((left + up) / 2);
			else if (filter === 4) {
				const p = left + up - upLeft;
				const pa = Math.abs(p - left);
				const pb = Math.abs(p - up);
				const pc = Math.abs(p - upLeft);
				value += pa <= pb && pa <= pc ? left : pb <= pc ? up : upLeft;
			}
			pixels[row * stride + i] = value & 0xff;
		}
	}
	return { ...header, channels, pixels };
}

for (const size of PNG_SIZES) {
	test(`participant-app-icon-${size}.png is a full-bleed opaque square drawn by the icon script`, () => {
		const png = decodePng(readFileSync(files.png[size]));
		assert.equal(png.width, size);
		assert.equal(png.height, size);
		assert.equal(png.bitDepth, 8);
		assert.equal(png.interlace, 0);
		// RGB: no alpha channel, so iOS has no transparent corner to fill with black.
		assert.equal(png.colorType, 2);
		// The corners are the brand blue, not rounded away.
		for (const [x, y] of [[0, 0], [size - 1, 0], [0, size - 1], [size - 1, size - 1]]) {
			const at = (y * size + x) * 3;
			assert.deepEqual([...png.pixels.subarray(at, at + 3)], BRAND_BLUE, `corner ${x},${y}`);
		}
		// The committed file is what the script draws: run it again after a design change.
		assert.ok(
			Buffer.from(renderIcon(size)).equals(png.pixels),
			'Run node wordpress-plugin/clm-overseer-suite/bin/make-web-app-icons.mjs to redraw the icons.'
		);
	});
}

test('the board sits inside the maskable safe zone', () => {
	const size = 512;
	const pixels = renderIcon(size);
	// Every pixel more than 40% of the side from the centre is the plain background.
	const radius = size * 0.4;
	for (let y = 0; y < size; y += 1) {
		for (let x = 0; x < size; x += 1) {
			const dx = x + 0.5 - size / 2;
			const dy = y + 0.5 - size / 2;
			if (dx * dx + dy * dy <= radius * radius) continue;
			const at = (y * size + x) * 3;
			assert.deepEqual([...pixels.subarray(at, at + 3)], BRAND_BLUE, `pixel ${x},${y}`);
		}
	}
});

test('participant-app-icon.svg is the same board as the PNGs', () => {
	assert.equal(readFileSync(files.svg, 'utf8'), iconSvg());
});

test('the board matches the Android launcher and Play icon', () => {
	const launcher = readFileSync(
		path.join(repositoryDirectory, 'android-app/app/src/main/res/drawable/ic_launcher_foreground.xml'),
		'utf8'
	);
	// The geometry bin/make-web-app-icons.mjs copies; a change there is a change here.
	assert.match(launcher, /M31,31h46a5,5 0,0 1,5 5v39a5,5 0,0 1,-5 5h-46a5,5 0,0 1,-5 -5v-39a5,5 0,0 1,5 -5z/);
	assert.match(launcher, /M26,42h56v11h-56z/);
	assert.match(launcher, /M38,24h6v14h-6zM64,24h6v14h-6zM37,60h12v7h-12zM57,60h14v7h-14z/);
	assert.match(launcher, /android:scaleX="0\.72"/);
	const colors = readFileSync(path.join(repositoryDirectory, 'android-app/app/src/main/res/values/colors.xml'), 'utf8');
	assert.match(colors, /<color name="brand_primary">#0E4C8A<\/color>/);
	assert.match(iconSvg(), /fill="#9CCCF8"/);
});

test('the manifest offers the PNGs as maskable icons too', () => {
	const manifest = readFileSync(path.join(pluginDirectory, 'templates/participant-web-manifest.php'), 'utf8');
	assert.equal((manifest.match(/'purpose' => 'maskable'/g) || []).length, 2);
	const template = readFileSync(path.join(pluginDirectory, 'templates/participant-web-app.php'), 'utf8');
	assert.match(template, /rel="apple-touch-icon" sizes="180x180"/);
});
