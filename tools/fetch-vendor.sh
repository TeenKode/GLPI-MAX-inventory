#!/usr/bin/env bash
# Reconstruct the exact offline vendor assets from version-pinned public sources.
# SHA256SUMS was generated from the previously tested complete package.
set -euo pipefail
cd "$(dirname "$0")/../mobilescan"
lock=SHA256SUMS
fetch() {
  local path=$1 expected candidate url
  shift
  expected=$(awk -v p="./$path" '$2==p {print $1}' "$lock")
  [[ $expected =~ ^[0-9a-f]{64}$ ]] || { echo "No pinned hash: $path" >&2; return 1; }
  if [[ -f "$path" ]] && printf '%s  %s\n' "$expected" "$path" | sha256sum --check --status; then return; fi
  mkdir -p "$(dirname "$path")"
  candidate=$(mktemp)
  for url in "$@"; do
    if curl --fail --location --silent --show-error --retry 2 --connect-timeout 20 --max-time 180 --output "$candidate" "$url" &&
       printf '%s  %s\n' "$expected" "$candidate" | sha256sum --check --status; then
      mv "$candidate" "$path"
      chmod 644 "$path"
      printf 'Verified %s\n' "$path"
      return 0
    fi
    echo "Download or checksum mismatch: $url" >&2
  done
  rm -f "$candidate"
  echo "Unable to reconstruct pinned dependency: $path" >&2
  return 1
}
v=public/vendor
cdn=https://cdn.jsdelivr.net/npm
unpkg=https://unpkg.com
raw=https://raw.githubusercontent.com
fetch "$v/zxing.js" "$cdn/@zxing/library@0.21.3/umd/index.min.js" "$unpkg/@zxing/library@0.21.3/umd/index.min.js"
fetch "$v/ZXING-LICENSE" "$cdn/@zxing/library@0.21.3/LICENSE" "$raw/zxing-js/library/v0.21.3/LICENSE" "$raw/zxing-js/library/0.21.3/LICENSE"
for f in tesseract.min.js worker.min.js; do
  fetch "$v/ocr/$f" "$cdn/tesseract.js@6.0.1/dist/$f" "$unpkg/tesseract.js@6.0.1/dist/$f"
done
fetch "$v/ocr/TESSERACT-JS-LICENSE" "$cdn/tesseract.js@6.0.1/LICENSE.md" "$cdn/tesseract.js@6.0.1/LICENSE" "$raw/naptha/tesseract.js/v6.0.1/LICENSE.md"
for f in tesseract-core-lstm.wasm tesseract-core-lstm.wasm.js tesseract-core-simd-lstm.wasm tesseract-core-simd-lstm.wasm.js; do
  fetch "$v/ocr/core/$f" "$cdn/tesseract.js-core@6.0.0/$f" "$unpkg/tesseract.js-core@6.0.0/$f"
done
fetch "$v/ocr/TESSERACT-CORE-LICENSE" "$cdn/tesseract.js-core@6.0.0/LICENSE" "$cdn/tesseract.js-core@6.0.0/LICENSE.md" "$raw/naptha/tesseract.js-core/v6.0.0/LICENSE"
for lang in eng rus; do
  fetch "$v/ocr/lang/$lang.traineddata.gz" "$cdn/@tesseract.js-data/$lang@1.0.0/4.0.0_fast/$lang.traineddata.gz" "$unpkg/@tesseract.js-data/$lang@1.0.0/4.0.0_fast/$lang.traineddata.gz" "$raw/naptha/tessdata/gh-pages/4.0.0_fast/$lang.traineddata.gz"
done
fetch "$v/ocr/TESSDATA-LICENSE" "$raw/tesseract-ocr/tessdata_fast/4.0.0/LICENSE" "$raw/tesseract-ocr/tessdata_fast/main/LICENSE" "$cdn/@tesseract.js-data/eng@1.0.0/LICENSE"
for f in ort.wasm.min.js ort-wasm-simd-threaded.mjs ort-wasm-simd-threaded.wasm; do
  fetch "$v/orientation/$f" "$cdn/onnxruntime-web@1.22.0/dist/$f" "$unpkg/onnxruntime-web@1.22.0/dist/$f"
done
fetch "$v/orientation/ONNXRUNTIME-LICENSE" "$cdn/onnxruntime-web@1.22.0/LICENSE" "$raw/microsoft/onnxruntime/v1.22.0/LICENSE"
model=https://huggingface.co/PaddlePaddle/PP-LCNet_x1_0_doc_ori_onnx/resolve/7330ab7039123e46af2dc03154b9969aa412c61d
fetch "$v/orientation/inference.onnx" "$model/inference.onnx"
fetch "$v/orientation/inference.yml" "$model/inference.yml"
fetch "$v/orientation/PADDLEOCR-LICENSE" "$raw/PaddlePaddle/PaddleOCR/v3.0.0/LICENSE" "$raw/PaddlePaddle/PaddleOCR/main/LICENSE" "$raw/PaddlePaddle/PaddleX/v3.0.0/LICENSE"
sha256sum --check "$lock"
