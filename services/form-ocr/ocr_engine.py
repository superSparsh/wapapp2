"""Tesseract OCR helpers ported from legacy python_media_processing.py."""

from __future__ import annotations

import logging
import os

import cv2
import numpy as np
from PIL import Image, ImageEnhance
import pytesseract

logging.basicConfig(level=logging.INFO)


def perform_ocr(image_path: str) -> str:
    try:
        logging.info("Performing OCR on: %s", image_path)
        processed_image_path = preprocess_image(image_path)
        image = Image.open(processed_image_path)
        text = pytesseract.image_to_string(image)
        logging.info("Extracted OCR Text: %s", text)

        if processed_image_path != image_path and os.path.exists(processed_image_path):
            os.remove(processed_image_path)

        return text
    except Exception as exc:  # noqa: BLE001
        logging.error("Error in perform_ocr: %s", exc)
        return ""


def preprocess_image(image_path: str) -> str:
    try:
        image = cv2.imread(image_path, cv2.IMREAD_COLOR)
        if image is None:
            return image_path

        gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
        blurred = cv2.GaussianBlur(gray, (5, 5), 0)
        thresholded = cv2.adaptiveThreshold(
            blurred, 255, cv2.ADAPTIVE_THRESH_GAUSSIAN_C, cv2.THRESH_BINARY, 11, 2
        )
        deskewed = deskew_image(thresholded)
        enhanced = enhance_contrast(deskewed)

        processed_path = f"processed_{os.path.basename(image_path)}"
        cv2.imwrite(processed_path, enhanced)
        return processed_path
    except Exception as exc:  # noqa: BLE001
        logging.error("Error in preprocess_image: %s", exc)
        return image_path


def deskew_image(image: np.ndarray) -> np.ndarray:
    try:
        coords = np.column_stack(np.where(image > 0))
        if coords.size == 0:
            return image

        angle = cv2.minAreaRect(coords)[-1]
        if angle < -45:
            angle = -(90 + angle)
        else:
            angle = -angle

        (h, w) = image.shape[:2]
        center = (w // 2, h // 2)
        matrix = cv2.getRotationMatrix2D(center, angle, 1.0)
        return cv2.warpAffine(
            image, matrix, (w, h), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE
        )
    except Exception as exc:  # noqa: BLE001
        logging.error("Error in deskew_image: %s", exc)
        return image


def enhance_contrast(image: np.ndarray) -> np.ndarray:
    try:
        pil_image = Image.fromarray(image)
        enhancer = ImageEnhance.Contrast(pil_image)
        enhanced = enhancer.enhance(2.0)
        return np.array(enhanced)
    except Exception as exc:  # noqa: BLE001
        logging.error("Error in enhance_contrast: %s", exc)
        return image
