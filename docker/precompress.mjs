// Writes a Brotli (.br) and a gzip (.gz) copy next to every text file of the
// built admin application, so the web server sends them as they are instead
// of compressing each response as it goes. Run once, at image build time:
//
//   node docker/precompress.mjs public/app
//
// Brotli at its highest quality is too slow to do per request and about a
// fifth smaller than gzip for JavaScript; done once here it costs seconds.

import { readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { join, extname } from 'node:path'
import { brotliCompressSync, gzipSync, constants } from 'node:zlib'

const root = process.argv[2]
if (!root) {
  console.error('usage: node precompress.mjs <directory>')
  process.exit(1)
}

const TEXT = new Set(['.js', '.mjs', '.css', '.html', '.svg', '.json', '.txt', '.webmanifest', '.map'])
let files = 0
let before = 0
let after = 0

function walk(dir) {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) {
      walk(path)
      continue
    }
    if (!TEXT.has(extname(name)) || statSync(path).size < 1024) continue

    const data = readFileSync(path)
    const br = brotliCompressSync(data, {
      params: {
        [constants.BROTLI_PARAM_QUALITY]: constants.BROTLI_MAX_QUALITY,
        [constants.BROTLI_PARAM_SIZE_HINT]: data.length,
      },
    })
    writeFileSync(path + '.br', br)
    writeFileSync(path + '.gz', gzipSync(data, { level: 9 }))

    files += 1
    before += data.length
    after += br.length
  }
}

walk(root)
console.log(`precompressed ${files} files: ${(before / 1024).toFixed(0)} KB -> ${(after / 1024).toFixed(0)} KB brotli`)
