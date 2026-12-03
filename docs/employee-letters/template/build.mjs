// Builds the sample and field-view documents from content.mjs.
//
//   node docs/employee-letters/template/build.mjs
//
// Uses only what is already on this computer: Node, the Playwright package in frontend/node_modules,
// and Microsoft Edge (to print the PDF). The Word file is written directly, with no library.
// This is a design prototype, not application code.

import { createRequire } from 'node:module'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { crc32, deflateRawSync } from 'node:zlib'
import { COMPANY, DOCUMENTS, PENDING, SAMPLE } from './content.mjs'

const FILLED = { ...COMPANY, ...SAMPLE }

const here = dirname(fileURLToPath(import.meta.url))
const root = join(here, '..')
const repo = join(root, '..', '..')
const { chromium } = createRequire(join(repo, 'frontend', 'package.json'))('playwright')
const logo = readFileSync(join(repo, 'frontend', 'src', 'assets', 'digikon-logo.png'))
const LOGO_RATIO = 96 / 346

const INK = '1D3338'
const GREEN = '7DD77F'
const MUTED = '5B6B70'
const LINE = 'D9E2E0'
const TINT = 'F3F7F6'
const TOTAL = 'E7F6E7'
const MARK = 'FFF1A8'

const MODES = {
  sample: {
    folder: 'samples',
    suffix: 'SAMPLE',
    watermark: 'SAMPLE',
    banner: 'SAMPLE · fictitious employee and salary · draft wording, not legally reviewed · yellow = detail still needed',
  },
  fields: {
    folder: 'fields',
    suffix: 'FIELDS',
    watermark: 'TEMPLATE',
    banner: 'TEMPLATE VIEW · yellow names are filled in when a document is generated · draft wording, not legally reviewed',
  },
}

/** Splits "**bold** and {{field}}" into runs. An unknown field stops the build: nothing half-filled is ever written. */
function runs(text, mode) {
  const out = []
  let bold = false
  for (const part of text.split(/(\*\*|\{\{[a-z_.]+\}\})/)) {
    if (part === '') continue
    if (part === '**') {
      bold = !bold
      continue
    }
    const field = /^\{\{([a-z_.]+)\}\}$/.exec(part)?.[1]
    const nowrap = field === 'employee.cnic'
    if (!field) out.push({ text: part, bold })
    else if (!(field in FILLED) && !(field in PENDING)) throw new Error(`Unknown field {{${field}}}`)
    else if (mode === 'fields') out.push({ text: `{{${field}}}`, bold, mark: true })
    else if (field in FILLED) out.push({ text: FILLED[field], bold, nowrap })
    else out.push({ text: PENDING[field], bold, mark: true })
  }
  return out
}

const escapeMarkup = (value) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

// ---------------------------------------------------------------------------------------------------------
// PDF (HTML printed by Edge). Layout is tables and blocks only, so it can be moved to a PHP PDF engine.

function html(doc, mode) {
  const t = (text) => runs(text, mode)
    .map((r) => {
      let s = escapeMarkup(r.text)
      if (r.mark) s = `<mark>${s}</mark>`
      if (r.nowrap) s = `<span style="white-space:nowrap">${s}</span>`
      return r.bold ? `<strong>${s}</strong>` : s
    })
    .join('')

  let clause = 0
  let sub = 0
  const render = (b) => {
    switch (b.type) {
      case 'meta':
        return `<table class="meta"><tr>${b.rows.map(([k, v], i) => `<td${i ? ' class="right"' : ''}><span>${k}</span> ${t(v)}</td>`).join('')}</tr></table>`
      case 'address':
        return `<div class="address">${b.lines.map((l) => `<div>${t(l)}</div>`).join('')}</div>`
      case 'title':
        return `<div class="title"><h1>${t(b.text)}</h1><div class="sub-title">${t(b.sub)}</div></div>`
      case 'p':
        return `<p>${t(b.text)}</p>`
      case 'h':
        return `<h2>${t(b.text)}</h2>`
      case 'clause':
        clause += 1
        sub = 0
        return `<h3><span class="n">${clause}.</span>${t(b.title)}</h3>`
      case 'sub':
        sub += 1
        return `<div class="clause-sub"><span class="n">${clause}.${sub}</span>${t(b.text)}</div>`
      case 'bullets':
        return `<ul>${b.items.map((i) => `<li>${t(i)}</li>`).join('')}</ul>`
      case 'parties':
        return `<table class="terms parties">${b.items.map((i) => `<tr><th>${i.label}</th><td>${t(i.text)}</td></tr>`).join('')}</table>`
      case 'terms':
        return `<table class="terms">${b.rows.map(([k, v]) => `<tr><th>${k}</th><td>${t(v)}</td></tr>`).join('')}</table>`
      case 'pay':
        return `<table class="pay"><tr><td>${b.label}</td><td class="amount">${t(b.amount)}</td></tr></table>`
      case 'signatures':
        return `<table class="signatures"><tr>${b.parties.map((p) => `<td class="party"><div class="party-head">${t(p.heading)}</div>${p.intro ? `<div class="intro">${t(p.intro)}</div>` : ''}<table>${p.fields.map(([k, v]) => `<tr><th>${k}</th><td class="${v ? '' : 'blank'}${k === 'Signature' ? ' sign' : ''}">${v ? t(v) : ''}</td></tr>`).join('')}</table></td>`).join('<td class="gap"></td>')}</tr></table>`
      default:
        throw new Error(`Unknown block ${b.type}`)
    }
  }

  // Keep a heading with what follows it, and keep the whole signature area on one page.
  const parts = []
  for (let i = 0; i < doc.blocks.length; i += 1) {
    const b = doc.blocks[i]
    if (b.group) {
      let group = ''
      while (i < doc.blocks.length && doc.blocks[i].group === b.group) group += render(doc.blocks[i++])
      i -= 1
      parts.push(`<div class="keep">${group}</div>`)
    } else if ((b.type === 'clause' || b.type === 'h') && doc.blocks[i + 1]) {
      const head = render(b)
      parts.push(`<div class="keep">${head}${render(doc.blocks[++i])}</div>`)
    } else {
      parts.push(render(b))
    }
  }

  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${doc.name}</title><style>
  * { box-sizing: border-box; }
  html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  body { margin: 0; font-family: Calibri, Carlito, Arial, sans-serif; font-size: 10.5pt; line-height: 1.42; color: #22333a; }
  p { margin: 0 0 7pt; }
  mark { background: #${MARK}; color: inherit; padding: 0 1px; }
  strong { color: #${INK}; }
  .keep { break-inside: avoid; page-break-inside: avoid; }
  .watermark { position: fixed; top: 42%; left: 0; width: 100%; text-align: center; font-size: 96pt; font-weight: 700;
    letter-spacing: 8pt; color: rgba(29, 51, 56, 0.07); transform: rotate(-35deg); }
  .meta { width: 100%; border-collapse: collapse; margin-bottom: 11pt; }
  .meta td { padding: 0; }
  .meta span { color: #${MUTED}; }
  .right { text-align: right; }
  .address { margin-bottom: 13pt; line-height: 1.35; }
  .title { margin: 0 0 12pt; padding-bottom: 7pt; border-bottom: 0.75pt solid #${LINE}; }
  h1 { margin: 0; font-family: Georgia, 'Times New Roman', serif; font-weight: 400; font-size: 20pt; line-height: 1.2; color: #${INK}; }
  .sub-title { margin-top: 2pt; color: #${MUTED}; }
  h2 { margin: 11pt 0 7pt; padding-left: 7pt; border-left: 3pt solid #${GREEN}; font-size: 12pt; line-height: 1.2; color: #${INK}; }
  h3 { position: relative; margin: 10pt 0 5pt; padding-left: 26pt; font-size: 11pt; color: #${INK}; }
  h3 .n, .clause-sub .n { position: absolute; left: 0; }
  .clause-sub { position: relative; padding-left: 26pt; margin-bottom: 5pt; break-inside: avoid; }
  .clause-sub .n { color: #${MUTED}; }
  ul { margin: 0 0 7pt; padding-left: 15pt; }
  li { margin-bottom: 3.5pt; break-inside: avoid; }
  li::marker { color: #4FAE55; }
  table.terms, table.pay { width: 100%; border-collapse: collapse; margin: 0 0 9pt; }
  .terms th, .terms td { border-bottom: 0.75pt solid #${LINE}; padding: 3.6pt 7pt; text-align: left; vertical-align: top; }
  .terms th { width: 30%; background: #${TINT}; font-weight: 700; color: #${INK}; }
  .terms tr:first-child th, .terms tr:first-child td { border-top: 0.75pt solid #${LINE}; }
  .parties td { padding-top: 6pt; padding-bottom: 6pt; }
  .pay { break-inside: avoid; }
  .pay td { background: #${TOTAL}; font-weight: 700; font-size: 11.5pt; color: #${INK}; border-bottom: 1.5pt solid #${GREEN}; padding: 7pt; }
  .pay .amount { text-align: right; width: 40%; }
  .signatures { width: 100%; border-collapse: collapse; margin: 8pt 0 0; break-inside: avoid; table-layout: fixed; }
  .party { vertical-align: top; width: 48%; border-top: 1.5pt solid #${INK}; padding-top: 6pt; }
  .gap { width: 4%; }
  .party-head { font-weight: 700; color: #${INK}; margin-bottom: 3pt; }
  .intro { font-size: 9.5pt; color: #${MUTED}; margin-bottom: 3pt; }
  .party table { width: 100%; border-collapse: collapse; }
  .party table th { width: 28%; text-align: left; font-weight: 400; color: #${MUTED}; padding: 4pt 0 1pt; vertical-align: bottom; }
  .party table td { padding: 4pt 0 1pt; vertical-align: bottom; }
  .party table td.blank { border-bottom: 0.75pt solid #9AABAF; height: 18pt; }
  .party table td.sign { height: 30pt; }
  </style></head><body>
  <div class="watermark">${MODES[mode].watermark}</div>
  <img src="data:image/png;base64,${logo.toString('base64')}" alt="" style="display:none">
  ${parts.join('\n')}
  </body></html>`
}

function chrome(doc, mode) {
  const t = (text) => runs(text, mode).map((r) => (r.mark ? `<span style="background:#${MARK}">${escapeMarkup(r.text)}</span>` : escapeMarkup(r.text))).join('')
  const base = 'width:100%;box-sizing:border-box;padding:0 20mm;font-family:Calibri,Arial,sans-serif;color:#5B6B70;-webkit-print-color-adjust:exact;'
  const header = `<div style="${base}font-size:8pt;margin-top:2mm;">
    <table style="width:100%;border-collapse:collapse;"><tr>
      <td style="padding:0;vertical-align:bottom;"><img src="data:image/png;base64,${logo.toString('base64')}" style="width:46mm;height:${(46 * LOGO_RATIO).toFixed(2)}mm;display:block;"></td>
      <td style="padding:0;vertical-align:bottom;text-align:right;line-height:1.35;font-size:8pt;">
        ${t('{{company.address}}')}<br>${t('{{company.phone}}')} &nbsp;·&nbsp; ${t('{{company.email}}')}<br>${t('{{company.website}}')}</td>
    </tr></table>
    <table style="width:100%;border-collapse:collapse;margin-top:2.2mm;"><tr>
      <td style="width:26%;border-top:2.25pt solid #${GREEN};padding:0;"></td><td style="border-top:2.25pt solid #${INK};padding:0;"></td></tr></table>
    <div style="text-align:center;color:#B3261E;font-size:7pt;margin-top:1mm;">${escapeMarkup(MODES[mode].banner)}</div></div>`
  const footer = `<div style="${base}font-size:8pt;margin-bottom:3mm;">
    ${doc.initials ? '<div style="text-align:right;margin-bottom:2mm;">Initials &nbsp; Company ________ &nbsp;&nbsp; Employee ________</div>' : ''}
    <table style="width:100%;border-collapse:collapse;border-top:0.75pt solid #${LINE};"><tr>
      <td style="padding:1.5mm 0 0;font-size:8pt;">Confidential &nbsp;·&nbsp; ${t(doc.reference)}</td>
      <td style="padding:1.5mm 0 0;font-size:8pt;text-align:right;">Page <span class="pageNumber"></span> of <span class="totalPages"></span></td>
    </tr></table></div>`
  return { header, footer }
}

// ---------------------------------------------------------------------------------------------------------
// Word (.docx = a zip of XML parts)

const WIDTH = 9638 // text width in twentieths of a point: A4 minus 20 mm margins
const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"'
const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'

function wRun(text, { bold, mark, color, size, italic, nowrap } = {}) {
  const props = [
    bold ? '<w:b/><w:bCs/>' : '',
    italic ? '<w:i/><w:iCs/>' : '',
    color ? `<w:color w:val="${color}"/>` : '',
    size ? `<w:sz w:val="${size}"/><w:szCs w:val="${size}"/>` : '',
    mark ? `<w:shd w:val="clear" w:color="auto" w:fill="${MARK}"/>` : '',
  ].join('')
  const pieces = nowrap ? text.split('-') : [text]
  const body = pieces.map((piece) => `<w:t xml:space="preserve">${escapeMarkup(piece)}</w:t>`).join('<w:noBreakHyphen/>')
  return `<w:r>${props ? `<w:rPr>${props}</w:rPr>` : ''}${body}</w:r>`
}

/** pPr children must stay in the order Word's schema expects. */
function wPara(content, { style, keepNext, keepLines, num, border, tabs, spacing, jc } = {}) {
  const props = [
    style ? `<w:pStyle w:val="${style}"/>` : '',
    keepNext ? '<w:keepNext/>' : '',
    keepLines ? '<w:keepLines/>' : '',
    num ? `<w:numPr><w:ilvl w:val="${num[1]}"/><w:numId w:val="${num[0]}"/></w:numPr>` : '',
    border ? `<w:pBdr>${border}</w:pBdr>` : '',
    tabs ? `<w:tabs>${tabs}</w:tabs>` : '',
    spacing ? `<w:spacing ${spacing}/>` : '',
    jc ? `<w:jc w:val="${jc}"/>` : '',
  ].join('')
  return `<w:p>${props ? `<w:pPr>${props}</w:pPr>` : ''}${content}</w:p>`
}

const edge = (side, color, size = 6) => (color ? `<w:${side} w:val="single" w:sz="${size}" w:space="0" w:color="${color}"/>` : `<w:${side} w:val="nil"/>`)

function wCell(width, content, { fill, top, bottom, vAlign } = {}) {
  const borders = top !== undefined || bottom !== undefined ? `<w:tcBorders>${top !== undefined ? edge('top', ...[].concat(top)) : ''}${bottom !== undefined ? edge('bottom', ...[].concat(bottom)) : ''}</w:tcBorders>` : ''
  return `<w:tc><w:tcPr><w:tcW w:w="${width}" w:type="dxa"/>${borders}${fill ? `<w:shd w:val="clear" w:color="auto" w:fill="${fill}"/>` : ''}${vAlign ? `<w:vAlign w:val="${vAlign}"/>` : ''}</w:tcPr>${content}</w:tc>`
}

function wTable(widths, rows, { margin = 100 } = {}) {
  const none = ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'].map((s) => `<w:${s} w:val="nil"/>`).join('')
  return `<w:tbl><w:tblPr><w:tblW w:w="${widths.reduce((a, b) => a + b, 0)}" w:type="dxa"/><w:tblBorders>${none}</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="${margin}" w:type="dxa"/><w:bottom w:w="40" w:type="dxa"/><w:right w:w="${margin}" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>${widths.map((w) => `<w:gridCol w:w="${w}"/>`).join('')}</w:tblGrid>${rows.map((cells) => `<w:tr><w:trPr><w:cantSplit/></w:trPr>${cells}</w:tr>`).join('')}</w:tbl>`
}

const spacer = (keepNext = false, size = 80) => wPara('', { keepNext, spacing: `w:before="0" w:after="0" w:line="${size}" w:lineRule="exact"` })

function wordBody(doc, mode) {
  const t = (text, extra = {}) => runs(text, mode).map((r) => wRun(r.text, { ...extra, bold: r.bold || extra.bold, mark: r.mark, nowrap: r.nowrap })).join('')
  const cellPara = (content, options = {}) => wPara(content, { style: 'TableText', ...options })

  return doc.blocks.map((b, index) => {
    const keepGroup = Boolean(b.group) && doc.blocks[index + 1]?.group === b.group
    switch (b.type) {
      case 'meta':
        return wPara(
          b.rows.map(([k, v], i) => `${i ? '<w:r><w:tab/></w:r>' : ''}${wRun(`${k} `, { color: MUTED })}${t(v)}`).join(''),
          { tabs: `<w:tab w:val="right" w:pos="${WIDTH}"/>`, spacing: 'w:after="220"' },
        )
      case 'address':
        return b.lines.map((l, i) => wPara(t(l), { spacing: `w:after="${i === b.lines.length - 1 ? 260 : 0}"` })).join('')
      case 'title':
        return wPara(t(b.text), { style: 'Title' }) + wPara(t(b.sub), { style: 'Subtitle' })
      case 'p':
        return wPara(t(b.text), { keepNext: keepGroup })
      case 'h':
        return wPara(t(b.text), { style: 'Heading1' })
      case 'clause':
        return wPara(t(b.title), { style: 'Heading2', num: [1, 0] })
      case 'sub':
        return wPara(t(b.text), { style: 'ClauseText', num: [1, 1] })
      case 'bullets':
        return b.items.map((i) => wPara(t(i), { style: 'Bullet', num: [2, 0] })).join('')
      case 'parties':
      case 'terms': {
        const rows = b.type === 'parties' ? b.items.map((i) => [i.label, i.text]) : b.rows
        const widths = [2891, WIDTH - 2891]
        return wTable(widths, rows.map(([k, v], i) => {
          const lines = { bottom: [LINE], ...(i === 0 ? { top: [LINE] } : {}) }
          return wCell(widths[0], cellPara(wRun(k, { bold: true, color: INK }), { keepNext: i < rows.length - 1 }), { fill: TINT, ...lines })
            + wCell(widths[1], cellPara(t(v), { keepNext: i < rows.length - 1 }), lines)
        })) + spacer(false, 160)
      }
      case 'pay': {
        const widths = [WIDTH - 2891, 2891]
        const cells = [b.label, b.amount].map((c, i) => wCell(widths[i], cellPara(t(c, { bold: true, color: INK, size: 23 }), { keepNext: keepGroup, jc: i ? 'right' : undefined, spacing: 'w:before="80" w:after="80"' }), { fill: TOTAL, bottom: [GREEN, 12] })).join('')
        return wTable(widths, [cells]) + spacer(keepGroup, 160)
      }
      case 'signatures': {
        const widths = [4620, WIDTH - 9240, 4620]
        const party = (p) => {
          const content = [
            cellPara(t(p.heading, { bold: true, color: INK }), { keepNext: true }),
            p.intro ? cellPara(t(p.intro, { italic: true, color: MUTED, size: 19 }), { keepNext: true }) : '',
            ...p.fields.map(([k, v], i) => cellPara(
              `${wRun(k, { color: MUTED })}<w:r><w:tab/></w:r>${v ? t(v) : '<w:r><w:rPr><w:u w:val="single" w:color="9AABAF"/></w:rPr><w:tab/></w:r>'}`,
              {
                keepNext: keepGroup || i < p.fields.length - 1,
                tabs: `<w:tab w:val="left" w:pos="1247"/><w:tab w:val="right" w:pos="${widths[0] - 120}"/>`,
                spacing: `w:before="${k === 'Signature' ? 300 : 100}" w:after="0"`,
              },
            )),
          ].join('')
          return wCell(widths[0], content, { top: [INK, 12] })
        }
        const cells = party(b.parties[0]) + wCell(widths[1], cellPara('', { keepNext: keepGroup })) + (b.parties[1] ? party(b.parties[1]) : '')
        return wTable(widths, [cells], { margin: 0 }) + spacer(keepGroup, 200)
      }
      default:
        throw new Error(`Unknown block ${b.type}`)
    }
  }).join('')
}

function wordHeader(mode) {
  const t = (text) => runs(text, mode).map((r) => wRun(r.text, { mark: r.mark, color: MUTED, size: 16 })).join('')
  const cx = 46 * 36000
  const cy = Math.round(cx * LOGO_RATIO)
  const drawing = `<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="${cx}" cy="${cy}"/><wp:docPr id="1" name="Digikon Solutions logo" descr="Digikon Solutions"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="1" name="logo.png"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="${cx}" cy="${cy}"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>`
  const formulas = ['sum #0 0 10800', 'prod #0 2 1', 'sum 21600 0 @1', 'sum 0 0 @2', 'sum 21600 0 @3', 'if @0 @3 0', 'if @0 21600 @1', 'if @0 0 @2', 'if @0 @4 21600'].map((e) => `<v:f eqn="${e}"/>`).join('')
  const watermark = `<w:r><w:pict><v:shapetype id="_x0000_t136" coordsize="21600,21600" o:spt="136" adj="10800" path="m@7,l@8,m@5,21600l@6,21600e"><v:formulas>${formulas}</v:formulas><v:path textpathok="t" o:connecttype="custom"/><v:textpath on="t" fitshape="t"/></v:shapetype><v:shape id="PowerPlusWaterMarkObject" o:spid="_x0000_s2049" type="#_x0000_t136" style="position:absolute;margin-left:0;margin-top:0;width:440pt;height:105pt;rotation:325;z-index:-251657216;mso-position-horizontal:center;mso-position-horizontal-relative:margin;mso-position-vertical:center;mso-position-vertical-relative:margin" o:allowincell="f" fillcolor="#1d3338" stroked="f"><v:fill opacity="4588f"/><v:textpath style="font-family:&quot;Calibri&quot;;font-size:1pt;font-weight:bold" string="${MODES[mode].watermark}"/></v:shape></w:pict></w:r>`
  const widths = [2900, WIDTH - 2900]
  const small = (content) => wPara(content, { style: 'HeaderText', jc: 'right' })
  const table = wTable(widths, [
    wCell(widths[0], wPara(drawing, { style: 'HeaderText' }), { vAlign: 'bottom', bottom: [GREEN, 18] })
      + wCell(widths[1], small(t('{{company.address}}')) + small(`${t('{{company.phone}}')}${wRun('  ·  ', { color: MUTED, size: 16 })}${t('{{company.email}}')}`) + small(t('{{company.website}}')), { vAlign: 'bottom', bottom: [INK, 18] }),
  ], { margin: 0 })
  return `${XML}<w:hdr ${NS}>${table}${wPara(watermark + wRun(MODES[mode].banner, { color: 'B3261E', size: 14 }), { style: 'HeaderText', jc: 'center', spacing: 'w:before="40"' })}</w:hdr>`
}

function wordFooter(doc, mode) {
  const small = { color: MUTED, size: 16 }
  const t = (text) => runs(text, mode).map((r) => wRun(r.text, { ...small, mark: r.mark })).join('')
  const field = (name) => `<w:fldSimple w:instr=" ${name} ">${wRun('1', small)}</w:fldSimple>`
  const initials = doc.initials ? wPara(wRun('Initials    Company ________    Employee ________', small), { style: 'HeaderText', jc: 'right', spacing: 'w:after="100"' }) : ''
  const line = wPara(
    `${wRun('Confidential  ·  ', small)}${t(doc.reference)}<w:r><w:tab/></w:r>${wRun('Page ', small)}${field('PAGE')}${wRun(' of ', small)}${field('NUMPAGES')}`,
    { style: 'HeaderText', border: `<w:top w:val="single" w:sz="6" w:space="4" w:color="${LINE}"/>`, tabs: `<w:tab w:val="right" w:pos="${WIDTH}"/>` },
  )
  return `${XML}<w:ftr ${NS}>${initials}${line}</w:ftr>`
}

function wordStyles() {
  const style = (id, name, pPr, rPr = '', next = 'Normal') => `<w:style w:type="paragraph" w:styleId="${id}"><w:name w:val="${name}"/><w:basedOn w:val="Normal"/><w:next w:val="${next}"/><w:qFormat/><w:pPr>${pPr}</w:pPr><w:rPr>${rPr}</w:rPr></w:style>`
  const size = (half) => `<w:sz w:val="${half}"/><w:szCs w:val="${half}"/>`
  const bold = '<w:b/><w:bCs/>'
  return `${XML}<w:styles ${NS}><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:color w:val="22333A"/>${size(21)}<w:lang w:val="en-GB"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="130" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>${[
    style('Title', 'Title', '<w:keepNext/><w:spacing w:after="20" w:line="240" w:lineRule="auto"/>', `<w:rFonts w:ascii="Georgia" w:hAnsi="Georgia"/><w:color w:val="${INK}"/>${size(40)}`),
    style('Subtitle', 'Subtitle', `<w:keepNext/><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="6" w:color="${LINE}"/></w:pBdr><w:spacing w:after="220"/>`, `<w:color w:val="${MUTED}"/>`),
    style('Heading1', 'heading 1', `<w:keepNext/><w:keepLines/><w:pBdr><w:left w:val="single" w:sz="24" w:space="7" w:color="${GREEN}"/></w:pBdr><w:spacing w:before="200" w:after="130"/><w:ind w:left="200"/><w:outlineLvl w:val="0"/>`, `${bold}<w:color w:val="${INK}"/>${size(24)}`),
    style('Heading2', 'heading 2', '<w:keepNext/><w:keepLines/><w:spacing w:before="180" w:after="90"/><w:outlineLvl w:val="1"/>', `${bold}<w:color w:val="${INK}"/>${size(22)}`, 'ClauseText'),
    style('ClauseText', 'Clause text', '<w:keepLines/><w:spacing w:after="90"/>'),
    style('Bullet', 'Bullet text', '<w:keepLines/><w:spacing w:after="60"/>'),
    style('TableText', 'Table text', '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>'),
    style('HeaderText', 'Header and footer text', '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>', size(16)),
  ].join('')}</w:styles>`
}

function wordNumbering() {
  const level = (ilvl, format, text, indent, rPr = '') => `<w:lvl w:ilvl="${ilvl}"><w:start w:val="1"/><w:numFmt w:val="${format}"/><w:lvlText w:val="${text}"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="${indent}" w:hanging="${indent > 400 ? 520 : 280}"/></w:pPr>${rPr ? `<w:rPr>${rPr}</w:rPr>` : ''}</w:lvl>`
  return `${XML}<w:numbering ${NS}><w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="multilevel"/>${level(0, 'decimal', '%1.', 520)}${level(1, 'decimal', '%1.%2', 520, `<w:color w:val="${MUTED}"/>`)}</w:abstractNum><w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="singleLevel"/>${level(0, 'bullet', '•', 300, '<w:color w:val="4FAE55"/>')}</w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num></w:numbering>`
}

function zip(files) {
  const locals = []
  const central = []
  let offset = 0
  for (const [name, data] of files) {
    const raw = Buffer.isBuffer(data) ? data : Buffer.from(data, 'utf8')
    const packed = deflateRawSync(raw)
    const path = Buffer.from(name)
    const common = Buffer.alloc(26)
    common.writeUInt16LE(20, 0)
    common.writeUInt16LE(8, 4) // deflate
    common.writeUInt16LE(0x21, 8) // fixed date, so rebuilding gives the same bytes
    common.writeUInt32LE(crc32(raw), 10)
    common.writeUInt32LE(packed.length, 14)
    common.writeUInt32LE(raw.length, 18)
    common.writeUInt16LE(path.length, 22)
    const local = Buffer.concat([Buffer.from([0x50, 0x4b, 3, 4]), common, path, packed])
    const tail = Buffer.alloc(14)
    tail.writeUInt32LE(offset, 10)
    central.push(Buffer.concat([Buffer.from([0x50, 0x4b, 1, 2, 20, 0]), common, tail, path]))
    locals.push(local)
    offset += local.length
  }
  const directory = Buffer.concat(central)
  const end = Buffer.alloc(22)
  end.writeUInt32LE(0x06054b50, 0)
  end.writeUInt16LE(files.length, 8)
  end.writeUInt16LE(files.length, 10)
  end.writeUInt32LE(directory.length, 12)
  end.writeUInt32LE(offset, 16)
  return Buffer.concat([...locals, directory, end])
}

function docx(doc, mode) {
  const office = 'application/vnd.openxmlformats-officedocument.wordprocessingml'
  const rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
  const relationships = (list) => `${XML}<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${list.map(([id, type, target]) => `<Relationship Id="${id}" Type="${type}" Target="${target}"/>`).join('')}</Relationships>`
  const overrides = [['document', 'document.main'], ['styles', 'styles'], ['numbering', 'numbering'], ['settings', 'settings'], ['header1', 'header'], ['footer1', 'footer']]
  const section = `<w:sectPr><w:headerReference w:type="default" r:id="rId4"/><w:footerReference w:type="default" r:id="rId5"/><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1928" w:right="1134" w:bottom="1361" w:left="1134" w:header="397" w:footer="397" w:gutter="0"/></w:sectPr>`
  return zip([
    ['[Content_Types].xml', `${XML}<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>${overrides.map(([part, type]) => `<Override PartName="/word/${part}.xml" ContentType="${office}.${type}+xml"/>`).join('')}<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>`],
    ['_rels/.rels', relationships([['rId1', `${rel}/officeDocument`, 'word/document.xml'], ['rId2', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml']])],
    ['docProps/core.xml', `${XML}<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>${doc.name} (${MODES[mode].suffix})</dc:title><dc:creator>Digikon Solutions</dc:creator></cp:coreProperties>`],
    ['word/document.xml', `${XML}<w:document ${NS}><w:body>${wordBody(doc, mode)}${section}</w:body></w:document>`],
    ['word/_rels/document.xml.rels', relationships([['rId1', `${rel}/styles`, 'styles.xml'], ['rId2', `${rel}/numbering`, 'numbering.xml'], ['rId3', `${rel}/settings`, 'settings.xml'], ['rId4', `${rel}/header`, 'header1.xml'], ['rId5', `${rel}/footer`, 'footer1.xml']])],
    ['word/styles.xml', wordStyles()],
    ['word/numbering.xml', wordNumbering()],
    ['word/settings.xml', `${XML}<w:settings ${NS}><w:defaultTabStop w:val="720"/><w:characterSpacingControl w:val="doNotCompress"/><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>`],
    ['word/header1.xml', wordHeader(mode)],
    ['word/_rels/header1.xml.rels', relationships([['rId1', `${rel}/image`, 'media/logo.png']])],
    ['word/footer1.xml', wordFooter(doc, mode)],
    ['word/media/logo.png', logo],
  ])
}

// ---------------------------------------------------------------------------------------------------------

const browser = await chromium.launch({ channel: 'msedge' })
try {
  const page = await browser.newPage()
  for (const [mode, settings] of Object.entries(MODES)) {
    mkdirSync(join(root, settings.folder), { recursive: true })
    for (const doc of DOCUMENTS) {
      const base = join(root, settings.folder, `${doc.key}-${settings.suffix}`)
      await page.setContent(html(doc, mode), { waitUntil: 'load' })
      const { header, footer } = chrome(doc, mode)
      await page.pdf({
        path: `${base}.pdf`,
        format: 'A4',
        printBackground: true,
        displayHeaderFooter: true,
        headerTemplate: header,
        footerTemplate: footer,
        margin: { top: '34mm', bottom: doc.initials ? '25mm' : '20mm', left: '20mm', right: '20mm' },
      })
      writeFileSync(`${base}.docx`, docx(doc, mode))
      console.log(`built ${settings.folder}/${doc.key}-${settings.suffix} (.pdf, .docx)`)
    }
  }
} finally {
  await browser.close()
}
