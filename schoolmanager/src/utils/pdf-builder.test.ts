import { PDFDocument } from 'pdf-lib';
import { describe, expect, it } from 'vitest';
import {
	applyDocumentFilterToImageData,
	detectDocumentCornersFromImageData,
	detectDocumentCornersOrNull,
	warpPerspectiveImageData,
	type QuadCorners,
} from './document-scanner';
import { mergeImagesAndPdfsToPdf, mergePdfBuffers } from './pdf-builder';

/** A PDF whose last object is damaged (no endobj): pdf-lib fails with "Failed to parse invalid PDF object". */
async function damagedPdfFile(name: string): Promise<File> {
	const doc = await PDFDocument.create();
	doc.addPage([595.28, 841.89]);
	const valid = new TextDecoder('latin1').decode(await doc.save({ useObjectStreams: false }));
	const damaged = valid.replace(/xref[\s\S]*$/, '99 0 obj\n<< /Broken [ 1 2 \n%%EOF');
	return new File([new TextEncoder().encode(damaged)], name, { type: 'application/pdf' });
}

describe('document-scanner & pdf-builder', () => {
	it('brightens gray paper background and keeps dark ink crisp', () => {
		const width = 4;
		const height = 4;
		const data = new Uint8ClampedArray(width * height * 4);

		// Fill all pixels with gray paper background (180, 180, 180)
		for (let i = 0; i < data.length; i += 4) {
			data[i] = 180;
			data[i + 1] = 180;
			data[i + 2] = 180;
			data[i + 3] = 255;
		}

		// Draw dark ink at pixel (1, 1)
		const inkIdx = (1 * width + 1) * 4;
		data[inkIdx] = 20;
		data[inkIdx + 1] = 20;
		data[inkIdx + 2] = 20;

		applyDocumentFilterToImageData(data, width, height);

		// Paper pixel (0, 0) should be brightened to white
		expect(data[0]).toBeGreaterThanOrEqual(245);
		expect(data[1]).toBeGreaterThanOrEqual(245);
		expect(data[2]).toBeGreaterThanOrEqual(245);

		// Ink pixel (1, 1) should remain dark
		expect(data[inkIdx]).toBeLessThanOrEqual(40);
		expect(data[inkIdx + 1]).toBeLessThanOrEqual(40);
		expect(data[inkIdx + 2]).toBeLessThanOrEqual(40);
	});

	it('merges a 1-page PDF and a 2-page PDF into a 3-page PDF', async () => {
		const doc1 = await PDFDocument.create();
		doc1.addPage([595.28, 841.89]);
		const bytes1 = await doc1.save();

		const doc2 = await PDFDocument.create();
		doc2.addPage([595.28, 841.89]);
		doc2.addPage([595.28, 841.89]);
		const bytes2 = await doc2.save();

		const mergedBytes = await mergePdfBuffers([bytes1, bytes2]);
		const mergedDoc = await PDFDocument.load(mergedBytes);

		expect(mergedDoc.getPageCount()).toBe(3);
	});

	it('pdf-lib cannot parse the damaged test PDF (precondition)', async () => {
		const file = await damagedPdfFile('kaputt.pdf');
		await expect(PDFDocument.load(new Uint8Array(await file.arrayBuffer()))).rejects.toThrow(
			'Failed to parse invalid PDF object',
		);
	});

	it('submits a single PDF unchanged, even if pdf-lib cannot parse it', async () => {
		const file = await damagedPdfFile('Hausübung.pdf');
		const result = await mergeImagesAndPdfsToPdf([{ kind: 'pdf', file }], {
			applyDocFilter: false,
			fileName: 'Titel.pdf',
		});
		expect(result).toBe(file);
	});

	it('names the damaged PDF when it has to be merged with other files', async () => {
		const ok = await PDFDocument.create();
		ok.addPage([595.28, 841.89]);
		const okFile = new File([new Uint8Array(await ok.save())], 'gut.pdf', { type: 'application/pdf' });
		const broken = await damagedPdfFile('kaputt.pdf');

		await expect(
			mergeImagesAndPdfsToPdf(
				[
					{ kind: 'pdf', file: okFile },
					{ kind: 'pdf', file: broken },
				],
				{ applyDocFilter: false },
			),
		).rejects.toThrow('Die PDF „kaputt.pdf“ ist beschädigt');
	});

	it('warps a skewed trapezoid inside a dark border into a clean white rectangle', () => {
		const srcW = 20;
		const srcH = 20;
		const src = new Uint8ClampedArray(srcW * srcH * 4);

		// Dark background (20, 20, 20)
		for (let i = 0; i < src.length; i += 4) {
			src[i] = 20;
			src[i + 1] = 20;
			src[i + 2] = 20;
			src[i + 3] = 255;
		}

		// Draw a white trapezoid inside x:[4..15], y:[4..15]
		for (let y = 4; y <= 15; y++) {
			const inset = Math.round(((15 - y) / 11) * 2);
			for (let x = 4 + inset; x <= 15 - inset; x++) {
				const idx = (y * srcW + x) * 4;
				src[idx] = 250;
				src[idx + 1] = 250;
				src[idx + 2] = 250;
			}
		}

		const corners: QuadCorners = [
			{ x: 6 / 19, y: 4 / 19 },
			{ x: 13 / 19, y: 4 / 19 },
			{ x: 15 / 19, y: 15 / 19 },
			{ x: 4 / 19, y: 15 / 19 },
		];

		const warped = warpPerspectiveImageData(src, srcW, srcH, corners, 8, 8);
		// Center and interior pixels of warped output should be bright white
		const centerIdx = (4 * 8 + 4) * 4;
		expect(warped[centerIdx]).toBeGreaterThanOrEqual(240);
		expect(warped[centerIdx + 1]).toBeGreaterThanOrEqual(240);
		expect(warped[centerIdx + 2]).toBeGreaterThanOrEqual(240);
	});

	it('detects bright paper corners over a dark background', () => {
		const w = 40;
		const h = 40;
		const data = new Uint8ClampedArray(w * h * 4);

		for (let y = 0; y < h; y++) {
			for (let x = 0; x < w; x++) {
				const idx = (y * w + x) * 4;
				const isPaper = x >= 6 && x <= 33 && y >= 5 && y <= 34;
				const val = isPaper ? 235 : 30;
				data[idx] = val;
				data[idx + 1] = val;
				data[idx + 2] = val;
				data[idx + 3] = 255;
			}
		}

		const [tl, tr, br, bl] = detectDocumentCornersFromImageData(data, w, h);
		expect(tl.x).toBeGreaterThan(0.1);
		expect(tl.x).toBeLessThan(0.22);
		expect(tl.y).toBeGreaterThan(0.08);
		expect(tl.y).toBeLessThan(0.2);

		expect(tr.x).toBeGreaterThan(0.78);
		expect(br.y).toBeGreaterThan(0.8);
		expect(bl.x).toBeLessThan(0.22);
	});

	it('returns null on uniform white images and ignores isolated bright specks on border', () => {
		const w = 40;
		const h = 40;
		const uniform = new Uint8ClampedArray(w * h * 4).fill(245);
		expect(detectDocumentCornersOrNull(uniform, w, h)).toBeNull();

		const noisy = new Uint8ClampedArray(w * h * 4);
		for (let y = 0; y < h; y++) {
			for (let x = 0; x < w; x++) {
				const idx = (y * w + x) * 4;
				const isPaper = x >= 8 && x <= 31 && y >= 8 && y <= 31;
				const val = isPaper ? 235 : 25;
				noisy[idx] = val;
				noisy[idx + 1] = val;
				noisy[idx + 2] = val;
				noisy[idx + 3] = 255;
			}
		}
		// Add an isolated bright speck near (1, 1) on the dark desk border
		const speckIdx = (1 * w + 1) * 4;
		noisy[speckIdx] = 255;
		noisy[speckIdx + 1] = 255;
		noisy[speckIdx + 2] = 255;

		const corners = detectDocumentCornersOrNull(noisy, w, h);
		expect(corners).not.toBeNull();
		expect(corners![0].x).toBeGreaterThan(0.15);
		expect(corners![0].y).toBeGreaterThan(0.15);
	});
});
