"""
HIRENOTE_FINAL_MODEL: which model writes the FINAL transcripts in the running service
(default small; a folder for the fine-tuned model). No Whisper model is loaded.

Run from services/:  .venv\\Scripts\\python -m unittest discover -s tests -v
"""

from __future__ import annotations

import tempfile
import unittest
from pathlib import Path
from unittest import mock

from app.config import SERVICES_DIR, AsrConfig, final_model_from_env, model_label


def setting(value: str):
    """Pretend HIRENOTE_FINAL_MODEL is `value`, whatever the real services/.env says."""
    return mock.patch("app.config.env_value", lambda name: value)


class FinalModelSettingTest(unittest.TestCase):
    def test_unset_keeps_default(self):
        with setting(""):
            self.assertEqual(final_model_from_env("small"), "small")

    def test_size_name_is_passed_through(self):
        with setting("medium"):
            self.assertEqual(final_model_from_env("small"), "medium")

    def test_existing_model_folder_is_used(self):
        with tempfile.TemporaryDirectory() as d:
            (Path(d) / "model.bin").write_bytes(b"x")
            with setting(d):
                self.assertEqual(final_model_from_env("small"), str(Path(d)))

    def test_relative_folder_is_taken_from_services(self):
        with setting("models/does-not-exist-hirenote-test"):
            with self.assertRaises(RuntimeError) as e:
                final_model_from_env("small")
        self.assertIn(str(SERVICES_DIR / "models" / "does-not-exist-hirenote-test"), str(e.exception))

    def test_folder_without_model_bin_is_refused(self):
        # Without this check faster-whisper would read the path as a Hugging Face repo id and try to download it.
        with tempfile.TemporaryDirectory() as d:
            with setting(d), self.assertRaises(RuntimeError) as e:
                final_model_from_env("small")
        self.assertIn("model.bin", str(e.exception))


class ModelLabelTest(unittest.TestCase):
    def test_label_is_folder_name_and_fits_asr_model_column(self):
        path = str(Path("C:/Users/someone/project/services/models/whisper-small-hirenote"))
        self.assertEqual(model_label(path), "whisper-small-hirenote")
        self.assertEqual(model_label("small"), "small")
        self.assertLessEqual(len(f"faster-whisper/{model_label(path)}/int8"), 64)   # transcript_segments.asr_model

    def test_public_dict_hides_path_but_to_dict_keeps_it(self):
        path = str(Path("C:/Users/someone/models/whisper-small-hirenote"))
        cfg = AsrConfig(model_size=path)
        self.assertEqual(cfg.public_dict()["model_size"], "whisper-small-hirenote")
        self.assertEqual(cfg.to_dict()["model_size"], path)          # used to rebuild per-connection configs


if __name__ == "__main__":
    unittest.main()
