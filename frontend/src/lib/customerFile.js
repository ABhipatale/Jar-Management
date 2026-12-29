/**
 * Reads a customer list (.xlsx or .csv) from the shop's old software, in the browser.
 * Returns the cells exactly as written; the server decides what they mean (CustomerImportService).
 */
const COLUMNS = {
  name: ['name', 'customer', 'customername'],
  mobile: ['mobile', 'mobileno', 'mobilenumber', 'phone'],
  balance: ['totalpayment', 'balance'],
  items: ['item', 'items'],
};
const clean = (s) => String(s).toLowerCase().replace(/[^a-z]/g, '');

/** An ExcelJS cell value as plain text. */
function cellText(v) {
  if (v === null || v === undefined) return '';
  if (typeof v !== 'object') return String(v);
  if (v.richText) return v.richText.map((r) => r.text).join('');
  if ('result' in v) return cellText(v.result); // formula
  if ('text' in v) return cellText(v.text); // link
  return String(v);
}

/** CSV text → [[line number, cells]] (quotes, commas and line breaks inside quotes are handled). */
function csvRows(text) {
  const rows = [];
  let cells = [];
  let cell = '';
  let quoted = false;
  const endRow = () => {
    cells.push(cell);
    rows.push([rows.length + 1, cells]);
    cells = [];
    cell = '';
  };
  const src = text.replace(/^\uFEFF/, '');
  for (let i = 0; i < src.length; i++) {
    const ch = src[i];
    if (quoted) {
      if (ch !== '"') cell += ch;
      else if (src[i + 1] === '"') { cell += '"'; i++; }
      else quoted = false;
    } else if (ch === '"') quoted = true;
    else if (ch === ',') { cells.push(cell); cell = ''; }
    else if (ch === '\n') endRow();
    else if (ch !== '\r') cell += ch;
  }
  if (cell || cells.length) endRow();
  return rows;
}

/** Finds the heading row, then picks the four columns by name (any order). */
function pick(rows) {
  for (let h = 0; h < Math.min(rows.length, 10); h++) {
    const heads = rows[h][1].map(clean);
    const at = Object.fromEntries(Object.entries(COLUMNS).map(([k, names]) => [k, heads.findIndex((x) => names.includes(x))]));
    if (Object.values(at).some((i) => i < 0)) continue;
    return rows
      .slice(h + 1)
      .map(([row, cells]) => ({ row, ...Object.fromEntries(Object.entries(at).map(([k, i]) => [k, cells[i] ?? ''])) }))
      .filter((r) => [r.name, r.mobile, r.balance, r.items].some((x) => x.trim() !== ''));
  }
  return null;
}

/** Throws Error('type' | 'columns' | 'empty' | 'read'). */
export async function readCustomerFile(file) {
  const ext = file.name.split('.').pop().toLowerCase();
  if (!['xlsx', 'csv'].includes(ext)) throw new Error('type');
  let sheets;
  try {
    if (ext === 'csv') sheets = [csvRows(await file.text())];
    else {
      const ExcelJS = (await import('exceljs')).default;
      const wb = new ExcelJS.Workbook();
      await wb.xlsx.load(await file.arrayBuffer());
      sheets = wb.worksheets.map((ws) => {
        const rows = [];
        ws.eachRow((r, n) => rows.push([n, Array.from({ length: ws.columnCount }, (_, i) => cellText(r.getCell(i + 1).value))]));
        return rows;
      });
    }
  } catch {
    throw new Error('read');
  }
  const found = sheets.map(pick).find(Boolean);
  if (!found) throw new Error('columns');
  if (!found.length) throw new Error('empty');
  return found;
}
