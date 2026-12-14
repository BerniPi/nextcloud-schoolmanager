// ---------------------------------------------------------------------------
// Standalone entry for the teacher-only PDF renderer (pdfjs-dist).
// The generated bundle js/schoolmanager-pdf.js is only included in the page
// for teachers (see templates/main.php + PageController). This entry exposes
// the functions from utils/pdf-renderer globally so they can be used on
// demand via utils/pdf-loader.ts.
// ---------------------------------------------------------------------------
import {
  collectRoundMaterialsForAi,
  renderSubmissionFilesForAi,
} from './utils/pdf-renderer';

export interface PdfRendererApi {
  collectRoundMaterialsForAi: typeof collectRoundMaterialsForAi;
  renderSubmissionFilesForAi: typeof renderSubmissionFilesForAi;
}

declare global {
  interface Window {
    SchoolManagerPdf?: PdfRendererApi;
  }
}

window.SchoolManagerPdf = {
  collectRoundMaterialsForAi,
  renderSubmissionFilesForAi,
};