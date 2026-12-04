/* =====================================================================
   ColorSense — finds which pages of a document actually contain color.

   Each page is drawn small on a <canvas> (with PDF.js for PDFs). We then look at
   the pixels: a pixel is "colored" when its red, green and blue values differ a lot
   (grey and black pixels have R ≈ G ≈ B). If more than a tiny share of the page is
   colored, the page is a color page.

   It all runs in the browser, so the file never has to be uploaded twice.
   ===================================================================== */
const ColorSense = {
  THUMB_WIDTH: 150,
  CHROMA_MIN: 48,          // how different R, G, B must be for a pixel to count as color
  PAGE_RATIO_MIN: 0.0015,  // 0.15 % of the page colored -> color page

  isColorCanvas(canvas) {
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    const { data } = ctx.getImageData(0, 0, canvas.width, canvas.height);
    let colored = 0;
    let total = 0;
    for (let i = 0; i < data.length; i += 8) {       // every 2nd pixel is enough
      const r = data[i], g = data[i + 1], b = data[i + 2], a = data[i + 3];
      if (a < 20) continue;
      total++;
      const max = Math.max(r, g, b);
      const min = Math.min(r, g, b);
      if (max - min > this.CHROMA_MIN && max > 60) colored++;
    }
    return total > 0 && colored / total > this.PAGE_RATIO_MIN;
  },

  /** Opens a PDF and returns { pageCount, renderPage(n) -> canvas }. */
  async openPdf(file) {
    if (!window.pdfjsLib) throw new Error('The PDF reader did not load. Check your internet connection and reload the page.');
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
    const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
    return {
      pageCount: pdf.numPages,
      renderPage: async (n) => {
        const page = await pdf.getPage(n);
        const base = page.getViewport({ scale: 1 });
        const viewport = page.getViewport({ scale: this.THUMB_WIDTH / base.width });
        const canvas = document.createElement('canvas');
        canvas.width = Math.ceil(viewport.width);
        canvas.height = Math.ceil(viewport.height);
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        await page.render({ canvasContext: ctx, viewport }).promise;
        return canvas;
      },
    };
  },

  /** Images print as a single page. */
  async renderImage(file) {
    const bitmap = await createImageBitmap(file);
    const scale = this.THUMB_WIDTH / bitmap.width;
    const canvas = document.createElement('canvas');
    canvas.width = this.THUMB_WIDTH;
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    canvas.getContext('2d', { willReadFrequently: true }).drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    return canvas;
  },
};
window.ColorSense = ColorSense;
