// Compose a generated Mermaid SVG and its annotations into a single offline figure.
import { readFileSync, writeFileSync } from 'node:fs';

const [sourcePath, flowPath, outputPath, id] = process.argv.slice(2);
const source = readFileSync(sourcePath, 'utf8');
const flow = readFileSync(flowPath, 'utf8').trim();
const title = source.match(/^%% @plate (.+)$/m)?.[1];
const subtitle = source.match(/^%% @subtitle (.+)$/m)?.[1] ?? '';
const notes = [...source.matchAll(/^%% @note ([^|]+)\|(.+)$/gm)];
const rows = [...source.matchAll(/^%% @row (.+)$/gm)].map(match => match[1].split('|'));
const tableTitle = source.match(/^%% @table (.+)$/m)?.[1] ?? '';
const scope = source.match(/^%% @scope (.+)$/m)?.[1] ?? 'SYSTEM FLOW';
const bounds = flow.match(/\bviewBox="([^"]+)"/)?.[1].split(/\s+/).map(Number);
if (!title || !bounds || bounds.length !== 4 || bounds.some(v => !Number.isFinite(v)) ||
    bounds[2] <= 0 || bounds[3] <= 0 || rows.some(row => row.length !== 3)) {
    throw new Error(`Invalid diagram plate metadata or SVG: ${sourcePath}`);
}

const [,, flowWidth, flowHeight] = bounds;
const width = 1060;
const margin = 30;
const leftWidth = 624;
const notesX = 672;
const notesWidth = width - notesX - margin;
const bodyY = 113;
const scale = Math.min(1.2, (leftWidth - 36) / flowWidth, 1050 / flowHeight);
const imageWidth = flowWidth * scale;
const imageHeight = flowHeight * scale;
const body = [];
const text = (x, y, content, css) =>
    `<text x="${x}" y="${y}" class="${css}">${escapeXml(content)}</text>`;
const rule = (x1, x2, y) => `<path d="M${x1} ${y}H${x2}" class="plate-rule"/>`;
let y = bodyY + 63;

function escapeXml(value) {
    return value.replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;'})[c]);
}

function wrap(value, maxLength) {
    const lines = [''];
    for (const word of value.trim().split(/\s+/)) {
        const last = lines.length - 1;
        if (lines[last] && lines[last].length + word.length + 1 > maxLength) {
            lines.push(word);
        } else {
            lines[last] += (lines[last] ? ' ' : '') + word;
        }
    }
    return lines;
}

if (rows.length) {
    body.push(text(notesX + 18, y, tableTitle, 'plate-heading'));
    y += 15;
    const columns = [notesX + 18, notesX + 156, notesX + 246];
    for (const [index, row] of rows.entries()) {
        body.push(rule(notesX + 18, notesX + notesWidth - 18, y));
        row.forEach((cell, col) => {
            body.push(text(columns[col], y + 19, cell.trim(), index === 0 ? 'plate-kicker' : 'plate-table-value'));
        });
        y += 30;
    }
    y += 16;
}
for (const [, heading, content] of notes) {
    body.push(text(notesX + 18, y, heading.trim(), 'plate-heading'));
    y += 22;
    for (const line of wrap(content, 41)) {
        body.push(text(notesX + 18, y, line, 'plate-note'));
        y += 21;
    }
    y += 25;
}

const bodyHeight = Math.ceil(Math.max(imageHeight + 77, y - bodyY + 4));
const height = bodyY + bodyHeight + 52;
const flowX = Math.round(margin + (leftWidth - imageWidth) / 2);
const flowY = bodyY + 47;
const inner = flow.replace(/^<svg\b[^>]*>/, open =>
    open.replace(/\swidth="[^"]*"/, '')
        .replace(/\sstyle="[^"]*"/, '')
        .replace('>', ` x="${flowX}" y="${flowY}" width="${imageWidth}" height="${imageHeight}">`));
writeFileSync(outputPath, `<svg id="${id}" xmlns="http://www.w3.org/2000/svg" width="100%" style="max-width: ${width}px; background-color: #fffefb;" viewBox="0 0 ${width} ${height}" role="img" aria-labelledby="${id}-title ${id}-description">
<title id="${id}-title">${escapeXml(title)}</title>
<desc id="${id}-description">${escapeXml(subtitle)}</desc>
<style>
#${id} .plate-title{font-family:Georgia,"Times New Roman",serif;font-size:32px;font-weight:700;fill:#211f1b}
#${id} .plate-subtitle{font-family:Georgia,"Times New Roman",serif;font-size:16px;font-style:italic;fill:#524a41}
#${id} .plate-kicker{font-family:Arial,sans-serif;font-size:12px;font-weight:700;letter-spacing:1px;fill:#37312a}
#${id} .plate-heading{font-family:Georgia,"Times New Roman",serif;font-size:17px;font-weight:700;fill:#28251f}
#${id} .plate-note{font-family:Georgia,"Times New Roman",serif;font-size:15px;fill:#37312a}
#${id} .plate-table-value{font-family:Arial,sans-serif;font-size:13px;fill:#1c334a}
#${id} .plate-rule{stroke:#a79f92;stroke-width:.8}
</style>
<rect width="${width}" height="${height}" fill="#fffefb"/>
${text(margin, 46, title, 'plate-title')}
${text(margin, 74, subtitle, 'plate-subtitle')}
<path d="M${margin} 88H${width-margin}" stroke="#25211c" stroke-width="2"/>
${rule(margin, width-margin, 94)}
<rect x="${margin}" y="${bodyY}" width="${leftWidth}" height="${bodyHeight}" fill="#fffefa" stroke="#514b42"/>
<rect x="${notesX}" y="${bodyY}" width="${notesWidth}" height="${bodyHeight}" fill="#faf8f2" stroke="#514b42" stroke-dasharray="5 4"/>
${text(margin+16, bodyY+24, scope, 'plate-kicker')}
${text(notesX+18, bodyY+24, 'OPERATIONAL NOTES', 'plate-kicker')}
${rule(margin+16, margin+leftWidth-16, bodyY+33)}
${rule(notesX+18, notesX+notesWidth-18, bodyY+33)}
${inner}
${body.join('\n')}
${rule(margin, width-margin, height-28)}
</svg>\n`);
