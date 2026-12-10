# Local orientation classifier

- Model: PaddlePaddle PP-LCNet_x1_0_doc_ori_onnx, Apache-2.0.
- Official model revision: 7330ab7039123e46af2dc03154b9969aa412c61d.
- https://huggingface.co/PaddlePaddle/PP-LCNet_x1_0_doc_ori_onnx/tree/7330ab7039123e46af2dc03154b9969aa412c61d
- Preprocessing follows inference.yml: RGB, resize short edge to 256, center crop 224, normalize with ImageNet mean/std, NCHW.
- Output classes: 0, 90, 180, 270 degrees. Output is already normalized probabilities.
- ONNX Runtime Web 1.22.0, MIT. Official npm tarball SHA512 integrity verified before extraction.
- https://github.com/microsoft/onnxruntime/tree/v1.22.0

Runtime uses single-thread WASM on the device; there are no remote inference or image-upload requests.
