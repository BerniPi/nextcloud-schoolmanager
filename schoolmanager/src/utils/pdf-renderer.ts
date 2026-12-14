import * as pdfjsLib from 'pdfjs-dist';
// @ts-expect-error pdfjs-dist worker bundle has no TypeScript declaration file
import * as pdfjsWorker from 'pdfjs-dist/build/pdf.worker.min.mjs';
import { isImageFileName, isPdfFileName, isTextFileName } from './hue';

// Register worker module on globalThis so pdfjs-dist works in-bundle without external worker URLs or blob: CSP issues
(globalThis as unknown as { pdfjsWorker?: unknown }).pdfjsWorker = pdfjsWorker;

const MAX_RENDER_DIM = 1400;
const JPEG_QUALITY = 0.78;

async function blobToResizedJpegDataUrl(blob: Blob): Promise<string> {
	let bitmap: ImageBitmap;
	try {
		bitmap = await createImageBitmap(blob, { imageOrientation: 'from-image' });
	} catch {
		bitmap = await createImageBitmap(blob);
	}
	try {
		const scale = Math.min(1, MAX_RENDER_DIM / Math.max(bitmap.width, bitmap.height));
		const w = Math.max(1, Math.round(bitmap.width * scale));
		const h = Math.max(1, Math.round(bitmap.height * scale));
		const canvas = document.createElement('canvas');
		canvas.width = w;
		canvas.height = h;
		const ctx = canvas.getContext('2d');
		if (!ctx) {
			throw new Error('Canvas 2D context is not available');
		}
		ctx.fillStyle = '#ffffff';
		ctx.fillRect(0, 0, w, h);
		ctx.drawImage(bitmap, 0, 0, w, h);
		return canvas.toDataURL('image/jpeg', JPEG_QUALITY);
	} finally {
		bitmap.close();
	}
}

async function pdfBufferToJpegDataUrls(buffer: ArrayBuffer, maxPages: number): Promise<string[]> {
	const loadingTask = pdfjsLib.getDocument({
		data: new Uint8Array(buffer),
		useSystemFonts: true,
	});
	const pdf = await loadingTask.promise;
	const pageCount = Math.min(pdf.numPages, maxPages);
	const results: string[] = [];

	try {
		for (let p = 1; p <= pageCount; p++) {
			const page = await pdf.getPage(p);
			const baseViewport = page.getViewport({ scale: 1 });
			const scale = Math.min(2, MAX_RENDER_DIM / Math.max(baseViewport.width, baseViewport.height));
			const viewport = page.getViewport({ scale });

			const canvas = document.createElement('canvas');
			canvas.width = Math.max(1, Math.round(viewport.width));
			canvas.height = Math.max(1, Math.round(viewport.height));
			const ctx = canvas.getContext('2d');
			if (!ctx) {
				throw new Error('Canvas 2D context is not available');
			}
			ctx.fillStyle = '#ffffff';
			ctx.fillRect(0, 0, canvas.width, canvas.height);

			await page.render({ canvasContext: ctx, viewport, canvas }).promise;
			results.push(canvas.toDataURL('image/jpeg', JPEG_QUALITY));
			page.cleanup();
		}
	} finally {
		await loadingTask.destroy();
	}

	return results;
}

export async function renderSubmissionFilesForAi(
	files: Array<{ url: string; fileName: string }>,
	maxTotalPages = 6,
): Promise<{ images: string[]; text: string }> {
	const images: string[] = [];
	const textParts: string[] = [];

	for (const file of files) {
		if (images.length >= maxTotalPages && !isTextFileName(file.fileName)) {
			break;
		}
		const resp = await fetch(file.url, { credentials: 'same-origin' });
		if (!resp.ok) {
			throw new Error(`Datei „${file.fileName}“ konnte nicht geladen werden (HTTP ${resp.status}).`);
		}

		if (isPdfFileName(file.fileName)) {
			const remaining = maxTotalPages - images.length;
			if (remaining > 0) {
				const buf = await resp.arrayBuffer();
				const pages = await pdfBufferToJpegDataUrls(buf, remaining);
				images.push(...pages);
			}
		} else if (isImageFileName(file.fileName)) {
			if (images.length < maxTotalPages) {
				const blob = await resp.blob();
				images.push(await blobToResizedJpegDataUrl(blob));
			}
		} else if (isTextFileName(file.fileName)) {
			const txt = (await resp.text()).trim();
			if (txt) {
				textParts.push(`--- ${file.fileName} ---\n${txt}`);
			}
		}
	}

	return {
		images,
		text: textParts.join('\n\n').slice(0, 12000),
	};
}
