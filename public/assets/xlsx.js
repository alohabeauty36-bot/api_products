'use strict';
// Ghi file Excel (.xlsx) ngay trên trình duyệt, không cần thư viện. File xlsx là một file zip chứa XML; ở đây không nén.

const CRC = Array.from({ length: 256 }, (_, n) => { for (let i = 0; i < 8; i++) n = n & 1 ? (n >>> 1) ^ 0xedb88320 : n >>> 1; return n >>> 0; });
const crc32 = (bytes) => { let c = 0xffffffff; for (const b of bytes) c = CRC[(c ^ b) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };

/** files: [[tên, chữ]] */
function zip(files) {
    const parts = [], index = [];
    let at = 0, indexSize = 0;
    const pack = (fields) => { const v = new DataView(new ArrayBuffer(fields.reduce((n, [size]) => n + size, 0))); let i = 0; for (const [size, value] of fields) { size === 2 ? v.setUint16(i, value, true) : v.setUint32(i, value, true); i += size; } return new Uint8Array(v.buffer); };
    for (const [name, text] of files) {
        const path = new TextEncoder().encode(name), data = new TextEncoder().encode(text);
        // phiên bản, cờ tên UTF-8, không nén, giờ và ngày 1/1/1980, mã kiểm, hai cỡ, độ dài tên
        const info = [[2, 20], [2, 0x800], [2, 0], [2, 0], [2, 33], [4, crc32(data)], [4, data.length], [4, data.length], [2, path.length], [2, 0]];
        const head = pack([[4, 0x04034b50], ...info]);
        const entry = pack([[4, 0x02014b50], [2, 20], ...info, [2, 0], [2, 0], [2, 0], [4, 0], [4, at]]);
        parts.push(head, path, data);
        index.push(entry, path);
        at += head.length + path.length + data.length;
        indexSize += entry.length + path.length;
    }
    return new Blob([...parts, ...index, pack([[4, 0x06054b50], [2, 0], [2, 0], [2, files.length], [2, files.length], [4, indexSize], [4, at], [2, 0]])],
        { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
}

/** Tải về một file Excel. sheets: [{ name, widths, rows }]; dòng đầu là tiêu đề. Số giữ dạng số, còn lại là chữ nên số điện thoại không mất số 0. */
function downloadXlsx(filename, sheets) {
    const esc = (s) => String(s ?? '').replace(/[\x00-\x08\x0b\x0c\x0e-\x1f\ufffe\uffff]/g, '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
    const cell = (v, r) => (typeof v === 'number' ? `<c s="${r ? 2 : 1}"><v>${v}</v></c>` : `<c t="inlineStr" s="${r ? 0 : 1}"><is><t xml:space="preserve">${esc(v)}</t></is></c>`);
    const xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n';
    const main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main', rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships', pkg = 'http://schemas.openxmlformats.org/package/2006';
    const type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
    const blob = zip([
        ['[Content_Types].xml', `${xml}<Types xmlns="${pkg}/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${type}.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="${type}.styles+xml"/>${sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="${type}.worksheet+xml"/>`).join('')}</Types>`],
        ['_rels/.rels', `${xml}<Relationships xmlns="${pkg}/relationships"><Relationship Id="rId1" Type="${rel}/officeDocument" Target="xl/workbook.xml"/></Relationships>`],
        ['xl/workbook.xml', `${xml}<workbook xmlns="${main}" xmlns:r="${rel}"><sheets>${sheets.map((s, i) => `<sheet name="${esc(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join('')}</sheets></workbook>`],
        ['xl/_rels/workbook.xml.rels', `${xml}<Relationships xmlns="${pkg}/relationships">${sheets.map((_, i) => `<Relationship Id="rId${i + 1}" Type="${rel}/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join('')}<Relationship Id="rId${sheets.length + 1}" Type="${rel}/styles" Target="styles.xml"/></Relationships>`],
        ['xl/styles.xml', `${xml}<styleSheet xmlns="${main}"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf xfId="0"/><xf xfId="0" fontId="1" applyFont="1"/><xf xfId="0" numFmtId="3" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`],
        ...sheets.map((s, i) => [`xl/worksheets/sheet${i + 1}.xml`, `${xml}<worksheet xmlns="${main}"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${s.widths.map((w, c) => `<col min="${c + 1}" max="${c + 1}" width="${w}" customWidth="1"/>`).join('')}</cols><sheetData>${s.rows.map((row, r) => `<row>${row.map((v) => cell(v, r)).join('')}</row>`).join('')}</sheetData></worksheet>`]),
    ]);
    const a = h('a', { href: URL.createObjectURL(blob), download: filename });
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 60000);
}
