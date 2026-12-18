import { PDFDocument } from 'pdf-lib';
import { processImageToJpegBytes, type QuadCorners, type RotationDeg } from './document-scanner';

export type StagedPdfSource =
	| {
			kind: 'image';
			file: File;
			rotationDeg: RotationDeg;
			autoPortrait: boolean;
			cropCorners?: QuadCorners | null;
	  }
	| {
			kind: 'pdf';
			file: File;
	  };

const A4_WIDTH = 595.28;
const A4_HEIGHT = 841.89;
const PAGE_MARGIN = 18;

export async function mergePdfBuffers(pdfBytesList: Uint8Array[]): Promise<Uint8Array> {
	const merged = await PDFDocument.create();
	for (const pdfBytes of pdfBytesList) {
		const srcDoc = await PDFDocument.load(pdfBytes, { ignoreEncryption: true });
		const copiedPages = await merged.copyPages(srcDoc, srcDoc.getPageIndices());
		for (const page of copiedPages) {
			merged.addPage(page);
		}
	}
	return await merged.save();
}

/**
 * pdf-lib is strict: PDFs with a damaged object (e.g. from some scanner or phone apps)
 * fail with "Failed to parse invalid PDF object". Such a file can still be submitted on
 * its own (see mergeImagesAndPdfsToPdf), so the error names the file and says what to do.
 */
async function loadSourcePdf(bytes: Uint8Array, fileName: string): Promise<PDFDocument> {
	try {
		return await PDFDocument.load(bytes, { ignoreEncryption: true });
	} catch {
		throw new Error(
			`Die PDF „${fileName}“ ist beschädigt und kann nicht mit anderen Dateien zusammengefasst werden. ` +
				'Gib sie bitte allein ab (andere Dateien aus der Liste entfernen) oder speichere sie neu als PDF.',
		);
	}
}

/**
 * Builds the single PDF of a submission. A lone PDF is returned unchanged: nothing to
 * merge, and damaged PDFs that pdf-lib cannot parse can still be submitted.
 */
export async function mergeImagesAndPdfsToPdf(
	sources: StagedPdfSource[],
	options: { applyDocFilter: boolean; fileName?: string },
): Promise<File> {
	if (sources.length === 0) {
		throw new Error('Keine Dateien zum Zusammenfügen ausgewählt.');
	}
	if (sources.length === 1 && sources[0].kind === 'pdf') {
		return sources[0].file;
	}

	const merged = await PDFDocument.create();
	const maxDrawW = A4_WIDTH - PAGE_MARGIN * 2;
	const maxDrawH = A4_HEIGHT - PAGE_MARGIN * 2;

	for (const source of sources) {
		if (source.kind === 'image') {
			const { bytes, width, height } = await processImageToJpegBytes(source.file, {
				applyDocFilter: options.applyDocFilter,
				rotationDeg: source.rotationDeg,
				autoPortrait: source.autoPortrait,
				cropCorners: source.cropCorners,
			});

			const embedded = await merged.embedJpg(bytes);
			const page = merged.addPage([A4_WIDTH, A4_HEIGHT]);

			const scale = Math.min(maxDrawW / width, maxDrawH / height);
			const drawW = width * scale;
			const drawH = height * scale;
			const x = (A4_WIDTH - drawW) / 2;
			const y = (A4_HEIGHT - drawH) / 2;

			page.drawImage(embedded, { x, y, width: drawW, height: drawH });
		} else {
			const pdfBytes = new Uint8Array(await source.file.arrayBuffer());
			const srcDoc = await loadSourcePdf(pdfBytes, source.file.name);
			const copiedPages = await merged.copyPages(srcDoc, srcDoc.getPageIndices());
			for (const page of copiedPages) {
				merged.addPage(page);
			}
		}
	}

	const outputBytes = await merged.save();
	const baseName = options.fileName?.trim() || 'Hausuebung.pdf';
	const fileName = baseName.toLowerCase().endsWith('.pdf') ? baseName : `${baseName}.pdf`;
	return new File([new Uint8Array(outputBytes)], fileName, { type: 'application/pdf' });
}
