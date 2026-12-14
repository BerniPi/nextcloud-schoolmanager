export type RotationDeg = 0 | 90 | 180 | 270;

export interface ProcessImageOptions {
	applyDocFilter: boolean;
	rotationDeg: RotationDeg;
	autoPortrait: boolean;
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

export async function processImageToJpegBytes(
	file: File,
	options: ProcessImageOptions,
): Promise<{ bytes: Uint8Array; width: number; height: number }> {
	const bitmap = await decodeImageBitmap(file);
	try {
		const effectiveRotation: RotationDeg =
			options.autoPortrait && options.rotationDeg === 0 && bitmap.width > bitmap.height
				? 90
				: options.rotationDeg;

		const swapsAxes = effectiveRotation === 90 || effectiveRotation === 270;
		const orientedW = swapsAxes ? bitmap.height : bitmap.width;
		const orientedH = swapsAxes ? bitmap.width : bitmap.height;

		const scale = Math.min(1, MAX_OUTPUT_WIDTH / orientedW, MAX_OUTPUT_HEIGHT / orientedH);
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

		if (options.applyDocFilter) {
			const imageData = ctx.getImageData(0, 0, targetW, targetH);
			applyDocumentFilterToImageData(imageData.data, targetW, targetH);
			ctx.putImageData(imageData, 0, 0);
		}

		const blob = await new Promise<Blob>((resolve, reject) => {
			canvas.toBlob(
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
		return { bytes, width: targetW, height: targetH };
	} finally {
		bitmap.close();
	}
}
