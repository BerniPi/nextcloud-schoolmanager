import { PDFDocument } from 'pdf-lib';
import { describe, expect, it } from 'vitest';
import { applyDocumentFilterToImageData } from './document-scanner';
import { mergePdfBuffers } from './pdf-builder';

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
});
