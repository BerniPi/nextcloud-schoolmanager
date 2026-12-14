export type RotationDeg = 0 | 90 | 180 | 270;

export interface NormalizedPoint {
	x: number;
	y: number;
}

/** [TopLeft, TopRight, BottomRight, BottomLeft] in normalized 0..1 coordinates */
export type QuadCorners = [NormalizedPoint, NormalizedPoint, NormalizedPoint, NormalizedPoint];

export const DEFAULT_QUAD: QuadCorners = [
	{ x: 0.04, y: 0.04 },
	{ x: 0.96, y: 0.04 },
	{ x: 0.96, y: 0.96 },
	{ x: 0.04, y: 0.96 },
];

export interface ProcessImageOptions {
	applyDocFilter: boolean;
	rotationDeg: RotationDeg;
	autoPortrait: boolean;
	cropCorners?: QuadCorners | null;
}

const MAX_OUTPUT_WIDTH = 1654;
const MAX_OUTPUT_HEIGHT = 2339;
const JPEG_QUALITY = 0.82;

function clampByte(value: number): number {
	if (value <= 0) return 0;
	if (value >= 255) return 255;
	return Math.round(value);
}

/**
 * Enhances a photographed document in-place on an RGBA pixel buffer:
 * estimates local paper brightness on a coarse grid to neutralize shadows,
 * pushes paper background toward white, and keeps handwriting crisp and dark.
 */
export function applyDocumentFilterToImageData(
	data: Uint8ClampedArray,
	width: number,
	height: number,
): void {
	if (width <= 0 || height <= 0 || data.length < width * height * 4) {
		return;
	}

	const cols = Math.min(8, width);
	const rows = Math.min(8, height);
	const grid = new Float32Array(cols * rows);

	for (let gy = 0; gy < rows; gy++) {
		const y0 = Math.floor((gy * height) / rows);
		const y1 = Math.max(y0 + 1, Math.floor(((gy + 1) * height) / rows));
		for (let gx = 0; gx < cols; gx++) {
			const x0 = Math.floor((gx * width) / cols);
			const x1 = Math.max(x0 + 1, Math.floor(((gx + 1) * width) / cols));

			const samples: number[] = [];
			const stepY = Math.max(1, Math.floor((y1 - y0) / 16));
			const stepX = Math.max(1, Math.floor((x1 - x0) / 16));

			for (let y = y0; y < y1; y += stepY) {
				const rowOffset = y * width * 4;
				for (let x = x0; x < x1; x += stepX) {
					const idx = rowOffset + x * 4;
					const lum = 0.299 * data[idx] + 0.587 * data[idx + 1] + 0.114 * data[idx + 2];
					samples.push(lum);
				}
			}

			samples.sort((a, b) => a - b);
			const p90Idx = Math.min(samples.length - 1, Math.floor(samples.length * 0.9));
			const cellWhite = samples.length > 0 ? samples[p90Idx] : 255;
			// Avoid over-brightening very dark regions (e.g. dark desk borders)
			grid[gy * cols + gx] = Math.max(120, Math.min(255, cellWhite));
		}
	}

	// Smooth grid with a 3x3 box filter to prevent block seams
	const smoothed = new Float32Array(cols * rows);
	for (let gy = 0; gy < rows; gy++) {
		for (let gx = 0; gx < cols; gx++) {
			let sum = 0;
			let count = 0;
			for (let dy = -1; dy <= 1; dy++) {
				const ny = gy + dy;
				if (ny < 0 || ny >= rows) continue;
				for (let dx = -1; dx <= 1; dx++) {
					const nx = gx + dx;
					if (nx < 0 || nx >= cols) continue;
					sum += grid[ny * cols + nx];
					count++;
				}
			}
			smoothed[gy * cols + gx] = sum / count;
		}
	}

	const blackPoint = 22;
	const whitePoint = 232;
	const contrastScale = 255 / (whitePoint - blackPoint);

	for (let y = 0; y < height; y++) {
		const fy = ((y + 0.5) / height) * rows - 0.5;
		const gy0 = Math.max(0, Math.min(rows - 1, Math.floor(fy)));
		const gy1 = Math.max(0, Math.min(rows - 1, gy0 + 1));
		const ty = Math.max(0, Math.min(1, fy - gy0));

		const rowOffset = y * width * 4;
		for (let x = 0; x < width; x++) {
			const fx = ((x + 0.5) / width) * cols - 0.5;
			const gx0 = Math.max(0, Math.min(cols - 1, Math.floor(fx)));
			const gx1 = Math.max(0, Math.min(cols - 1, gx0 + 1));
			const tx = Math.max(0, Math.min(1, fx - gx0));

			const top = smoothed[gy0 * cols + gx0] * (1 - tx) + smoothed[gy0 * cols + gx1] * tx;
			const bottom = smoothed[gy1 * cols + gx0] * (1 - tx) + smoothed[gy1 * cols + gx1] * tx;
			const localWhite = top * (1 - ty) + bottom * ty;

			const whiteScale = 255 / localWhite;
			const idx = rowOffset + x * 4;

			data[idx] = clampByte((data[idx] * whiteScale - blackPoint) * contrastScale);
			data[idx + 1] = clampByte((data[idx + 1] * whiteScale - blackPoint) * contrastScale);
			data[idx + 2] = clampByte((data[idx + 2] * whiteScale - blackPoint) * contrastScale);
		}
	}
}

async function decodeImageBitmap(file: File): Promise<ImageBitmap> {
	try {
		return await createImageBitmap(file, { imageOrientation: 'from-image' });
	} catch {
		return await createImageBitmap(file);
	}
}

function cloneDefaultQuad(): QuadCorners {
	return [
		{ ...DEFAULT_QUAD[0] },
		{ ...DEFAULT_QUAD[1] },
		{ ...DEFAULT_QUAD[2] },
		{ ...DEFAULT_QUAD[3] },
	];
}

/**
 * Solves for a 3x3 homography matrix (row-major, h[8] = 1) mapping `fromPts` to `toPts`.
 */
export function computeHomographyMatrix(
	fromPts: [NormalizedPoint, NormalizedPoint, NormalizedPoint, NormalizedPoint],
	toPts: [NormalizedPoint, NormalizedPoint, NormalizedPoint, NormalizedPoint],
): number[] | null {
	const a: number[][] = [];
	const b: number[] = [];

	for (let i = 0; i < 4; i++) {
		const { x, y } = fromPts[i];
		const { x: u, y: v } = toPts[i];
		a.push([x, y, 1, 0, 0, 0, -u * x, -u * y]);
		b.push(u);
		a.push([0, 0, 0, x, y, 1, -v * x, -v * y]);
		b.push(v);
	}

	// 8x8 Gaussian elimination with partial pivoting
	for (let col = 0; col < 8; col++) {
		let maxRow = col;
		let maxVal = Math.abs(a[col][col]);
		for (let row = col + 1; row < 8; row++) {
			const val = Math.abs(a[row][col]);
			if (val > maxVal) {
				maxVal = val;
				maxRow = row;
			}
		}
		if (maxVal < 1e-10) {
			return null;
		}
		if (maxRow !== col) {
			[a[col], a[maxRow]] = [a[maxRow], a[col]];
			[b[col], b[maxRow]] = [b[maxRow], b[col]];
		}

		const pivot = a[col][col];
		for (let j = col; j < 8; j++) {
			a[col][j] /= pivot;
		}
		b[col] /= pivot;

		for (let row = 0; row < 8; row++) {
			if (row === col) continue;
			const factor = a[row][col];
			if (factor === 0) continue;
			for (let j = col; j < 8; j++) {
				a[row][j] -= factor * a[col][j];
			}
			b[row] -= factor * b[col];
		}
	}

	return [b[0], b[1], b[2], b[3], b[4], b[5], b[6], b[7], 1];
}

export function computeWarpedDimensions(
	srcW: number,
	srcH: number,
	corners: QuadCorners,
): { width: number; height: number } {
	const [tl, tr, br, bl] = corners;
	const topW = Math.hypot((tr.x - tl.x) * srcW, (tr.y - tl.y) * srcH);
	const botW = Math.hypot((br.x - bl.x) * srcW, (br.y - bl.y) * srcH);
	const leftH = Math.hypot((bl.x - tl.x) * srcW, (bl.y - tl.y) * srcH);
	const rightH = Math.hypot((br.x - tr.x) * srcW, (br.y - tr.y) * srcH);

	const rawW = Math.max(1, (topW + botW) / 2);
	const rawH = Math.max(1, (leftH + rightH) / 2);
	const scale = Math.min(1, MAX_OUTPUT_WIDTH / rawW, MAX_OUTPUT_HEIGHT / rawH);

	return {
		width: Math.max(1, Math.round(rawW * scale)),
		height: Math.max(1, Math.round(rawH * scale)),
	};
}

/**
 * Warps a trapezoid region (`corners` in 0..1) into a straight rectangle of `dstW x dstH`
 * using inverse homography mapping and bilinear interpolation.
 */
export function warpPerspectiveImageData(
	srcData: Uint8ClampedArray,
	srcW: number,
	srcH: number,
	corners: QuadCorners,
	dstW: number,
	dstH: number,
): Uint8ClampedArray {
	const out = new Uint8ClampedArray(dstW * dstH * 4);
	if (srcW <= 0 || srcH <= 0 || dstW <= 0 || dstH <= 0) {
		return out;
	}

	const maxDstX = Math.max(1, dstW - 1);
	const maxDstY = Math.max(1, dstH - 1);
	const maxSrcX = Math.max(0, srcW - 1);
	const maxSrcY = Math.max(0, srcH - 1);

	const dstPts: [NormalizedPoint, NormalizedPoint, NormalizedPoint, NormalizedPoint] = [
		{ x: 0, y: 0 },
		{ x: maxDstX, y: 0 },
		{ x: maxDstX, y: maxDstY },
		{ x: 0, y: maxDstY },
	];
	const srcPts: [NormalizedPoint, NormalizedPoint, NormalizedPoint, NormalizedPoint] = [
		{ x: corners[0].x * maxSrcX, y: corners[0].y * maxSrcY },
		{ x: corners[1].x * maxSrcX, y: corners[1].y * maxSrcY },
		{ x: corners[2].x * maxSrcX, y: corners[2].y * maxSrcY },
		{ x: corners[3].x * maxSrcX, y: corners[3].y * maxSrcY },
	];

	const h = computeHomographyMatrix(dstPts, srcPts);
	if (!h) {
		return out;
	}

	for (let dy = 0; dy < dstH; dy++) {
		const dstRowOffset = dy * dstW * 4;
		for (let dx = 0; dx < dstW; dx++) {
			const w = h[6] * dx + h[7] * dy + 1;
			let sx = (h[0] * dx + h[1] * dy + h[2]) / w;
			let sy = (h[3] * dx + h[4] * dy + h[5]) / w;

			if (sx < 0) sx = 0;
			else if (sx > maxSrcX) sx = maxSrcX;
			if (sy < 0) sy = 0;
			else if (sy > maxSrcY) sy = maxSrcY;

			const x0 = Math.floor(sx);
			const y0 = Math.floor(sy);
			const x1 = Math.min(maxSrcX, x0 + 1);
			const y1 = Math.min(maxSrcY, y0 + 1);
			const fx = sx - x0;
			const fy = sy - y0;

			const i00 = (y0 * srcW + x0) * 4;
			const i10 = (y0 * srcW + x1) * 4;
			const i01 = (y1 * srcW + x0) * 4;
			const i11 = (y1 * srcW + x1) * 4;

			const w00 = (1 - fx) * (1 - fy);
			const w10 = fx * (1 - fy);
			const w01 = (1 - fx) * fy;
			const w11 = fx * fy;

			const outIdx = dstRowOffset + dx * 4;
			out[outIdx] = Math.round(srcData[i00] * w00 + srcData[i10] * w10 + srcData[i01] * w01 + srcData[i11] * w11);
			out[outIdx + 1] = Math.round(
				srcData[i00 + 1] * w00 + srcData[i10 + 1] * w10 + srcData[i01 + 1] * w01 + srcData[i11 + 1] * w11,
			);
			out[outIdx + 2] = Math.round(
				srcData[i00 + 2] * w00 + srcData[i10 + 2] * w10 + srcData[i01 + 2] * w01 + srcData[i11 + 2] * w11,
			);
			out[outIdx + 3] = 255;
		}
	}

	return out;
}

/**
 * Noise-resistant paper-corner detector comparing center brightness against outer border.
 * Returns null if no clear paper sheet against a darker background is found.
 */
export function detectDocumentCornersOrNull(
	data: Uint8ClampedArray,
	width: number,
	height: number,
): QuadCorners | null {
	if (width < 8 || height < 8 || data.length < width * height * 4) {
		return null;
	}

	const gridW = Math.min(120, width);
	const gridH = Math.min(120, height);
	const lums = new Float32Array(gridW * gridH);

	let borderSum = 0;
	let borderCount = 0;
	let centerSum = 0;
	let centerCount = 0;

	const borderMarginX = Math.max(1, Math.floor(gridW * 0.06));
	const borderMarginY = Math.max(1, Math.floor(gridH * 0.06));
	const centerX0 = Math.floor(gridW * 0.25);
	const centerX1 = Math.ceil(gridW * 0.75);
	const centerY0 = Math.floor(gridH * 0.25);
	const centerY1 = Math.ceil(gridH * 0.75);

	for (let gy = 0; gy < gridH; gy++) {
		const y = Math.min(height - 1, Math.floor((gy * height) / gridH));
		const rowOffset = y * width * 4;
		const isBorderY = gy < borderMarginY || gy >= gridH - borderMarginY;
		const isCenterY = gy >= centerY0 && gy < centerY1;
		for (let gx = 0; gx < gridW; gx++) {
			const x = Math.min(width - 1, Math.floor((gx * width) / gridW));
			const idx = rowOffset + x * 4;
			const lum = 0.299 * data[idx] + 0.587 * data[idx + 1] + 0.114 * data[idx + 2];
			lums[gy * gridW + gx] = lum;
			if (isBorderY || gx < borderMarginX || gx >= gridW - borderMarginX) {
				borderSum += lum;
				borderCount++;
			}
			if (isCenterY && gx >= centerX0 && gx < centerX1) {
				centerSum += lum;
				centerCount++;
			}
		}
	}

	if (borderCount === 0 || centerCount === 0) {
		return null;
	}

	const borderLum = borderSum / borderCount;
	const centerLum = centerSum / centerCount;
	if (centerLum - borderLum < 20) {
		return null;
	}

	const threshold = borderLum + (centerLum - borderLum) * 0.45;
	const mask = new Uint8Array(gridW * gridH);
	for (let i = 0; i < lums.length; i++) {
		if (lums[i] >= threshold) {
			mask[i] = 1;
		}
	}

	// 3x3 majority filter to ignore isolated bright reflections/specks on the desk
	let minSum = Infinity;
	let maxSum = -Infinity;
	let minDiff = Infinity;
	let maxDiff = -Infinity;

	let tl: NormalizedPoint = { x: DEFAULT_QUAD[0].x, y: DEFAULT_QUAD[0].y };
	let tr: NormalizedPoint = { x: DEFAULT_QUAD[1].x, y: DEFAULT_QUAD[1].y };
	let br: NormalizedPoint = { x: DEFAULT_QUAD[2].x, y: DEFAULT_QUAD[2].y };
	let bl: NormalizedPoint = { x: DEFAULT_QUAD[3].x, y: DEFAULT_QUAD[3].y };
	let hits = 0;

	for (let gy = 0; gy < gridH; gy++) {
		const ny = gridH > 1 ? gy / (gridH - 1) : 0;
		for (let gx = 0; gx < gridW; gx++) {
			let neighbors = 0;
			for (let dy = -1; dy <= 1; dy++) {
				const nyIdx = gy + dy;
				if (nyIdx < 0 || nyIdx >= gridH) continue;
				for (let dx = -1; dx <= 1; dx++) {
					const nxIdx = gx + dx;
					if (nxIdx < 0 || nxIdx >= gridW) continue;
					neighbors += mask[nyIdx * gridW + nxIdx];
				}
			}
			if (neighbors < 5) continue;
			hits++;
			const nx = gridW > 1 ? gx / (gridW - 1) : 0;
			const sum = nx + ny;
			const diff = nx - ny;
			if (sum < minSum) {
				minSum = sum;
				tl = { x: nx, y: ny };
			}
			if (sum > maxSum) {
				maxSum = sum;
				br = { x: nx, y: ny };
			}
			if (diff > maxDiff) {
				maxDiff = diff;
				tr = { x: nx, y: ny };
			}
			if (diff < minDiff) {
				minDiff = diff;
				bl = { x: nx, y: ny };
			}
		}
	}

	if (hits < 12) {
		return null;
	}

	const validOrder =
		tl.x < tr.x - 0.15 &&
		bl.x < br.x - 0.15 &&
		tl.y < bl.y - 0.15 &&
		tr.y < br.y - 0.15;

	if (!validOrder) {
		return null;
	}

	const area =
		0.5 *
		Math.abs(
			tl.x * tr.y - tr.x * tl.y +
				(tr.x * br.y - br.x * tr.y) +
				(br.x * bl.y - bl.x * br.y) +
				(bl.x * tl.y - tl.x * bl.y),
		);
	if (area < 0.18 || area > 0.94) {
		return null;
	}

	return [tl, tr, br, bl];
}

/**
 * Lightweight paper-corner suggestion comparing center brightness against outer border.
 */
export function detectDocumentCornersFromImageData(
	data: Uint8ClampedArray,
	width: number,
	height: number,
): QuadCorners {
	return detectDocumentCornersOrNull(data, width, height) ?? cloneDefaultQuad();
}

function drawOrientedBitmap(
	bitmap: ImageBitmap,
	rotationDeg: RotationDeg,
	autoPortrait: boolean,
	maxW: number,
	maxH: number,
): {
	canvas: HTMLCanvasElement;
	ctx: CanvasRenderingContext2D;
	width: number;
	height: number;
	effectiveRotation: RotationDeg;
} {
	const effectiveRotation: RotationDeg =
		autoPortrait && rotationDeg === 0 && bitmap.width > bitmap.height ? 90 : rotationDeg;

	const swapsAxes = effectiveRotation === 90 || effectiveRotation === 270;
	const orientedW = swapsAxes ? bitmap.height : bitmap.width;
	const orientedH = swapsAxes ? bitmap.width : bitmap.height;

	const scale = Math.min(1, maxW / orientedW, maxH / orientedH);
	const targetW = Math.max(1, Math.round(orientedW * scale));
	const targetH = Math.max(1, Math.round(orientedH * scale));

	const canvas = document.createElement('canvas');
	canvas.width = targetW;
	canvas.height = targetH;

	const ctx = canvas.getContext('2d');
	if (!ctx) {
		throw new Error('Canvas 2D context is not available');
	}

	ctx.fillStyle = '#ffffff';
	ctx.fillRect(0, 0, targetW, targetH);

	ctx.save();
	ctx.translate(targetW / 2, targetH / 2);
	ctx.rotate((effectiveRotation * Math.PI) / 180);
	const drawW = swapsAxes ? targetH : targetW;
	const drawH = swapsAxes ? targetW : targetH;
	ctx.drawImage(bitmap, -drawW / 2, -drawH / 2, drawW, drawH);
	ctx.restore();

	return { canvas, ctx, width: targetW, height: targetH, effectiveRotation };
}

export async function detectDocumentCornersForFile(
	file: File,
	rotationDeg: RotationDeg,
	autoPortrait: boolean,
): Promise<QuadCorners | null> {
	const bitmap = await decodeImageBitmap(file);
	try {
		const { ctx, width, height } = drawOrientedBitmap(bitmap, rotationDeg, autoPortrait, 320, 420);
		const imgData = ctx.getImageData(0, 0, width, height);
		return detectDocumentCornersOrNull(imgData.data, width, height);
	} finally {
		bitmap.close();
	}
}

export async function renderOrientedPreview(
	file: File,
	rotationDeg: RotationDeg,
	autoPortrait: boolean,
): Promise<{
	dataUrl: string;
	width: number;
	height: number;
	suggestedCorners: QuadCorners;
	effectiveRotation: RotationDeg;
}> {
	const bitmap = await decodeImageBitmap(file);
	try {
		const { canvas, ctx, width, height, effectiveRotation } = drawOrientedBitmap(
			bitmap,
			rotationDeg,
			autoPortrait,
			900,
			1200,
		);
		const imgData = ctx.getImageData(0, 0, width, height);
		const suggestedCorners = detectDocumentCornersFromImageData(imgData.data, width, height);
		return {
			dataUrl: canvas.toDataURL('image/jpeg', 0.85),
			width,
			height,
			suggestedCorners,
			effectiveRotation,
		};
	} finally {
		bitmap.close();
	}
}

export async function renderStagedThumbnail(
	file: File,
	options: {
		rotationDeg: RotationDeg;
		autoPortrait: boolean;
		cropCorners?: QuadCorners | null;
	},
): Promise<string> {
	const bitmap = await decodeImageBitmap(file);
	try {
		const hasCrop = !!options.cropCorners;
		const { canvas: srcCanvas, ctx: srcCtx, width: srcW, height: srcH } = drawOrientedBitmap(
			bitmap,
			options.rotationDeg,
			options.autoPortrait,
			hasCrop ? 700 : 240,
			hasCrop ? 900 : 320,
		);

		let outCanvas = srcCanvas;
		if (options.cropCorners) {
			const srcImageData = srcCtx.getImageData(0, 0, srcW, srcH);
			const rawDims = computeWarpedDimensions(srcW, srcH, options.cropCorners);
			const thumbScale = Math.min(1, 240 / rawDims.width, 320 / rawDims.height);
			const dstW = Math.max(1, Math.round(rawDims.width * thumbScale));
			const dstH = Math.max(1, Math.round(rawDims.height * thumbScale));
			const warpedBytes = warpPerspectiveImageData(
				srcImageData.data,
				srcW,
				srcH,
				options.cropCorners,
				dstW,
				dstH,
			);
			outCanvas = document.createElement('canvas');
			outCanvas.width = dstW;
			outCanvas.height = dstH;
			const outCtx = outCanvas.getContext('2d');
			if (!outCtx) {
				throw new Error('Canvas 2D context is not available');
			}
			const outImageData = outCtx.createImageData(dstW, dstH);
			outImageData.data.set(warpedBytes);
			outCtx.putImageData(outImageData, 0, 0);
		}

		return outCanvas.toDataURL('image/jpeg', 0.8);
	} finally {
		bitmap.close();
	}
}

export async function processImageToJpegBytes(
	file: File,
	options: ProcessImageOptions,
): Promise<{ bytes: Uint8Array; width: number; height: number }> {
	const bitmap = await decodeImageBitmap(file);
	try {
		const hasCrop = !!options.cropCorners;
		const { canvas: srcCanvas, ctx: srcCtx, width: srcW, height: srcH } = drawOrientedBitmap(
			bitmap,
			options.rotationDeg,
			options.autoPortrait,
			hasCrop ? 2200 : MAX_OUTPUT_WIDTH,
			hasCrop ? 2200 : MAX_OUTPUT_HEIGHT,
		);

		let outCanvas = srcCanvas;
		let outW = srcW;
		let outH = srcH;

		if (options.cropCorners) {
			const srcImageData = srcCtx.getImageData(0, 0, srcW, srcH);
			const dstDims = computeWarpedDimensions(srcW, srcH, options.cropCorners);
			const warpedBytes = warpPerspectiveImageData(
				srcImageData.data,
				srcW,
				srcH,
				options.cropCorners,
				dstDims.width,
				dstDims.height,
			);
			if (options.applyDocFilter) {
				applyDocumentFilterToImageData(warpedBytes, dstDims.width, dstDims.height);
			}
			outCanvas = document.createElement('canvas');
			outCanvas.width = dstDims.width;
			outCanvas.height = dstDims.height;
			const outCtx = outCanvas.getContext('2d');
			if (!outCtx) {
				throw new Error('Canvas 2D context is not available');
			}
			const outImageData = outCtx.createImageData(dstDims.width, dstDims.height);
			outImageData.data.set(warpedBytes);
			outCtx.putImageData(outImageData, 0, 0);
			outW = dstDims.width;
			outH = dstDims.height;
		} else if (options.applyDocFilter) {
			const imageData = srcCtx.getImageData(0, 0, srcW, srcH);
			applyDocumentFilterToImageData(imageData.data, srcW, srcH);
			srcCtx.putImageData(imageData, 0, 0);
		}

		const blob = await new Promise<Blob>((resolve, reject) => {
			outCanvas.toBlob(
				(result) => {
					if (result) {
						resolve(result);
					} else {
						reject(new Error('Failed to encode JPEG image'));
					}
				},
				'image/jpeg',
				JPEG_QUALITY,
			);
		});

		const bytes = new Uint8Array(await blob.arrayBuffer());
		return { bytes, width: outW, height: outH };
	} finally {
		bitmap.close();
	}
}
