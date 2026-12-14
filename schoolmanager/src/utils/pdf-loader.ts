// ---------------------------------------------------------------------------
// Loader für das Lehrkräfte-PDF-Renderer-Bundle (js/schoolmanager-pdf.js).
// Für Lehrkräfte ist das Script bereits fest in der Seite eingebunden
// (templates/main.php + PageController); dieser Loader ist der Fallback für
// Fälle, in denen das Bundle fehlt (z. B. Randfälle der Rollen-Erkennung).
// Er wird bei Bedarf injiziert und das Ergebnis zwischengespeichert.
// ---------------------------------------------------------------------------
import { appUrl } from '../api/client';
import type { PdfRendererApi } from '../pdf-entry';

const PDF_BUNDLE_PATH = '/js/schoolmanager-pdf.js';
const PDF_LOAD_TIMEOUT_MS = 20000;

let loadPromise: Promise<PdfRendererApi> | null = null;

function injectPdfBundle(): Promise<void> {
	return new Promise((resolve, reject) => {
		const script = document.createElement('script');
		script.src = appUrl(PDF_BUNDLE_PATH);
		const timer = window.setTimeout(() => {
			script.remove();
			reject(new Error('Zeitüberschreitung beim Laden des PDF-Renderers.'));
		}, PDF_LOAD_TIMEOUT_MS);
		script.onload = () => {
			window.clearTimeout(timer);
			resolve();
		};
		script.onerror = () => {
			window.clearTimeout(timer);
			script.remove();
			reject(new Error('PDF-Renderer-Bundle konnte nicht geladen werden.'));
		};
		document.head.appendChild(script);
	});
}

export async function loadPdfRenderer(): Promise<PdfRendererApi> {
	if (window.SchoolManagerPdf) {
		return window.SchoolManagerPdf;
	}
	if (!loadPromise) {
		loadPromise = injectPdfBundle()
			.then(() => {
				if (!window.SchoolManagerPdf) {
					throw new Error('PDF-Renderer wurde nicht korrekt geladen.');
				}
				return window.SchoolManagerPdf;
			})
			.catch((err: unknown) => {
				// Bei Fehlern nicht cachen, damit der nächste Versuch neu startet.
				loadPromise = null;
				throw err;
			});
	}
	return loadPromise;
}