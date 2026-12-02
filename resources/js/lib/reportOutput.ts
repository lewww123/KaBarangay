type PaperSize = 'A4' | 'SHORT' | 'LONG';

const PAPER_DIMENSIONS: Record<PaperSize, [number, number]> = {
    A4: [210, 297],
    SHORT: [215.9, 279.4],
    LONG: [215.9, 330.2],
};

export function reportPaperDimensions(
    size: string,
    orientation: string,
): [number, number] {
    const [width, height] =
        PAPER_DIMENSIONS[
            (size.toUpperCase() as PaperSize) in PAPER_DIMENSIONS
                ? (size.toUpperCase() as PaperSize)
                : 'A4'
        ];
    return orientation === 'landscape' ? [height, width] : [width, height];
}

export function reportPrintCss(size: string, orientation: string): string {
    const [width, height] = reportPaperDimensions(size, orientation);
    return `@page { size: ${width}mm ${height}mm; margin: 12mm; }\n@media print { body * { visibility: hidden !important; } #reports-center-print, #reports-center-print * { visibility: visible !important; } #reports-center-print { position: absolute !important; inset: 0 auto auto 0 !important; width: 100% !important; max-width: none !important; box-shadow: none !important; border: 0 !important; } }`;
}

async function waitForImages(root: HTMLElement): Promise<void> {
    await document.fonts.ready;
    const images = Array.from(root.querySelectorAll('img'));
    await Promise.all(
        images.map((image) => {
            if (image.complete) {
                return Promise.resolve();
            }
            return new Promise<void>((resolve) => {
                image.addEventListener('load', () => resolve(), { once: true });
                image.addEventListener('error', () => resolve(), {
                    once: true,
                });
            });
        }),
    );
}

export async function captureReportPdf(
    element: HTMLElement,
    title: string,
    size: string,
    orientation: string,
): Promise<Blob> {
    await waitForImages(element);
    const [{ toPng }, { jsPDF }] = await Promise.all([
        import('html-to-image'),
        import('jspdf'),
    ]);
    const image = await toPng(element, {
        pixelRatio: 2,
        backgroundColor: '#ffffff',
        cacheBust: true,
        style: {
            position: 'static',
            margin: '0',
            transform: 'none',
            boxShadow: 'none',
        },
    });
    const [pageWidth, pageHeight] = reportPaperDimensions(size, orientation);
    const pdf = new jsPDF({
        orientation: orientation === 'landscape' ? 'landscape' : 'portrait',
        unit: 'mm',
        format: [pageWidth, pageHeight],
        compress: true,
    });
    pdf.setProperties({ title });
    const source = new Image();
    source.src = image;
    await source.decode();
    const pixelsPerMm = source.width / pageWidth;
    const pageHeightPixels = Math.max(1, Math.floor(pageHeight * pixelsPerMm));
    let offset = 0;
    let first = true;
    while (offset < source.height) {
        const sliceHeight = Math.min(pageHeightPixels, source.height - offset);
        const canvas = document.createElement('canvas');
        canvas.width = source.width;
        canvas.height = sliceHeight;
        const context = canvas.getContext('2d');
        if (context === null) {
            break;
        }
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(
            source,
            0,
            offset,
            source.width,
            sliceHeight,
            0,
            0,
            source.width,
            sliceHeight,
        );
        if (!first) {
            pdf.addPage();
        }
        pdf.addImage(
            canvas.toDataURL('image/png'),
            'PNG',
            0,
            0,
            pageWidth,
            sliceHeight / pixelsPerMm,
        );
        first = false;
        offset += sliceHeight;
    }

    return pdf.output('blob');
}

export function downloadReportPdf(blob: Blob, filename: string): void {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}
