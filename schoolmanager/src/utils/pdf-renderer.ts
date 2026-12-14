import * as pdfjsLib from 'pdfjs-dist';
// @ts-expect-error pdfjs-dist worker bundle has no TypeScript declaration file
import * as pdfjsWorker from 'pdfjs-dist/build/pdf.worker.min.mjs';
import {
	extractMaterialSearchTerms,
	isImageFileName,
	isPdfFileName,
	isTextFileName,
	parsePageNumbers,
	rankMaterialPages,
} from './hue';
import type { CourseMaterialFile, HueRound } from '../types';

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

async function pdfBufferToJpegDataUrls(
	buffer: ArrayBuffer,
	maxPages: number,
	pageSpec?: string | null,
): Promise<string[]> {
	const loadingTask = pdfjsLib.getDocument({
		data: new Uint8Array(buffer),
		useSystemFonts: true,
	});
	const pdf = await loadingTask.promise;
	const targetPages = parsePageNumbers(pageSpec, pdf.numPages, maxPages);
	const results: string[] = [];

	try {
		for (const p of targetPages) {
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

export async function renderPdfSpecificPagesForAi(
	fileUrl: string,
	fileName: string,
	pageSpec?: string | null,
	maxPages = 4,
): Promise<{ images: string[]; text: string }> {
	const resp = await fetch(fileUrl, { credentials: 'same-origin' });
	if (!resp.ok) {
		throw new Error(`Material „${fileName}“ konnte nicht geladen werden (HTTP ${resp.status}).`);
	}
	if (isPdfFileName(fileName)) {
		const buf = await resp.arrayBuffer();
		return {
			images: await pdfBufferToJpegDataUrls(buf, maxPages, pageSpec),
			text: '',
		};
	}
	if (isImageFileName(fileName)) {
		const blob = await resp.blob();
		return { images: [await blobToResizedJpegDataUrl(blob)], text: '' };
	}
	if (isTextFileName(fileName)) {
		return { images: [], text: (await resp.text()).trim().slice(0, 6000) };
	}
	return { images: [], text: '' };
}

export async function autoSearchPdfPagesForAi(
	fileUrl: string,
	fileName: string,
	title: string,
	description?: string | null,
	maxPages = 4,
): Promise<{ images: string[]; text: string }> {
	const query = extractMaterialSearchTerms(title, description);
	if (query.exerciseNumbers.length === 0 && query.keywords.length === 0) {
		return { images: [], text: '' };
	}

	const resp = await fetch(fileUrl, { credentials: 'same-origin' });
	if (!resp.ok) {
		return { images: [], text: '' };
	}

	if (isTextFileName(fileName)) {
		const txt = (await resp.text()).trim();
		return { images: [], text: txt.slice(0, 6000) };
	}

	if (!isPdfFileName(fileName)) {
		return { images: [], text: '' };
	}

	const buf = await resp.arrayBuffer();
	const loadingTask = pdfjsLib.getDocument({
		data: new Uint8Array(buf),
		useSystemFonts: true,
	});
	const pdf = await loadingTask.promise;

	try {
		const pageTexts: string[] = [];
		for (let p = 1; p <= pdf.numPages; p++) {
			const page = await pdf.getPage(p);
			const textContent = await page.getTextContent();
			const str = textContent.items
				.map((it) => ('str' in it ? it.str : ''))
				.join(' ');
			pageTexts.push(str);
			page.cleanup();
		}

		const matchedPages = rankMaterialPages(pageTexts, query, maxPages);
		if (matchedPages.length === 0) {
			return { images: [], text: '' };
		}

		const images: string[] = [];
		for (const p of matchedPages) {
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
			images.push(canvas.toDataURL('image/jpeg', JPEG_QUALITY));
			page.cleanup();
		}

		return { images, text: '' };
	} finally {
		await loadingTask.destroy();
	}
}

export async function collectRoundMaterialsForAi(
	round: HueRound,
	helpers: {
		angabeUrl: string;
		solutionUrl: string;
		listMaterials: () => Promise<CourseMaterialFile[]>;
		materialUrl: (fileName: string) => string;
	},
): Promise<{
	angabeImages: string[];
	angabeText: string;
	solutionImages: string[];
	solutionText: string;
}> {
	const angabeRendered = round.hasAngabe
		? await renderSubmissionFilesForAi(
				[{ url: helpers.angabeUrl, fileName: round.angabeFileName || 'angabe.pdf' }],
				4,
			).catch(() => ({ images: [] as string[], text: '' }))
		: { images: [] as string[], text: '' };

	const solutionRendered = round.hasSolution
		? await renderSubmissionFilesForAi(
				[{ url: helpers.solutionUrl, fileName: round.solutionFileName || 'musterloesung.pdf' }],
				4,
			).catch(() => ({ images: [] as string[], text: '' }))
		: { images: [] as string[], text: '' };

	let bookRendered = { images: [] as string[], text: '' };
	let solutionBookRendered = { images: [] as string[], text: '' };

	if (round.bookFileName) {
		bookRendered = round.bookPages?.trim()
			? await renderPdfSpecificPagesForAi(
					helpers.materialUrl(round.bookFileName),
					round.bookFileName,
					round.bookPages,
					4,
				).catch(() => ({ images: [] as string[], text: '' }))
			: await autoSearchPdfPagesForAi(
					helpers.materialUrl(round.bookFileName),
					round.bookFileName,
					round.title,
					round.description,
					4,
				).catch(() => ({ images: [] as string[], text: '' }));
	}

	if (round.solutionBookFileName) {
		solutionBookRendered = round.solutionBookPages?.trim()
			? await renderPdfSpecificPagesForAi(
					helpers.materialUrl(round.solutionBookFileName),
					round.solutionBookFileName,
					round.solutionBookPages,
					4,
				).catch(() => ({ images: [] as string[], text: '' }))
			: await autoSearchPdfPagesForAi(
					helpers.materialUrl(round.solutionBookFileName),
					round.solutionBookFileName,
					round.title,
					round.description,
					4,
				).catch(() => ({ images: [] as string[], text: '' }));
	}

	// If teacher didn't pick specific books, auto-search all PDFs in the course _Material folder
	if (!round.bookFileName && !round.solutionBookFileName) {
		const materials = await helpers.listMaterials().catch(() => [] as CourseMaterialFile[]);
		for (const mat of materials) {
			if (!isPdfFileName(mat.name) && !isTextFileName(mat.name)) continue;
			const isSolutionBook = /l[öo]s|solution|antwort/i.test(mat.name);
			const target = isSolutionBook ? solutionBookRendered : bookRendered;
			if (target.images.length >= 4) continue;

			const hit = await autoSearchPdfPagesForAi(
				helpers.materialUrl(mat.name),
				mat.name,
				round.title,
				round.description,
				4 - target.images.length,
			).catch(() => ({ images: [] as string[], text: '' }));

			target.images.push(...hit.images);
			if (hit.text) {
				target.text = [target.text, hit.text].filter(Boolean).join('\n\n');
			}
		}
	}

	return {
		angabeImages: [...angabeRendered.images, ...bookRendered.images].slice(0, 4),
		angabeText: [angabeRendered.text, bookRendered.text].filter(Boolean).join('\n\n'),
		solutionImages: [...solutionRendered.images, ...solutionBookRendered.images].slice(0, 4),
		solutionText: [solutionRendered.text, solutionBookRendered.text].filter(Boolean).join('\n\n'),
	};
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
