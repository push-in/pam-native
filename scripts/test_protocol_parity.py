import importlib.util
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parent
SPEC = importlib.util.spec_from_file_location("protocol_parity", ROOT / "protocol-parity.py")
assert SPEC is not None and SPEC.loader is not None
subject = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(subject)


class ProtocolParityTests(unittest.TestCase):
    def test_repository_protocols_match(self):
        subject.verify()

    def test_repository_protocols_need_no_rust_sources(self):
        repository = ROOT.parent
        with tempfile.TemporaryDirectory() as directory:
            for name in ("android", "engine", "ios", "packages"):
                (Path(directory) / name).symlink_to(repository / name, target_is_directory=True)
            subject.verify(Path(directory))

    def test_c_headers_keep_the_native_profile(self):
        header = "\n".join([
            "#ifndef KEYS_H",
            "#define KEYS_H",
            "#ifndef PAM_ENGINE_DESKTOP",
            "#define PAM_ENGINE_DESKTOP 0",
            "#endif",
            "#ifdef __cplusplus",
            "#define PAM_MAX_NODES 1",
            "#endif",
            "enum pam_prop_key {",
            "    PAM_PROP_TEXT = 1,",
            "#if !PAM_ENGINE_DESKTOP",
            "    PAM_PROP_NATIVE_ONLY = 1001,",
            "#else",
            "    PAM_PROP_DESKTOP_ONLY = 2001,",
            "#endif",
            "};",
            "#if PAM_ENGINE_DESKTOP",
            "#define PAM_MAX_NODES ((size_t)7)",
            "#else",
            "#define PAM_MAX_NODES ((size_t)100 * 1000)",
            "#endif",
            "#endif",
        ])
        native = subject.c_native_profile(header, "fixture")
        self.assertEqual(
            {1: subject.Entry("TEXT", 1), 1001: subject.Entry("NATIVE_ONLY", 1001)},
            subject.c_enum(native, "pam_prop_key", "PAM_PROP_", "fixture"),
        )
        self.assertEqual(100_000, subject.c_define(native, "MAX_NODES", "fixture"))
        with self.assertRaisesRegex(ValueError, "unsupported conditional"):
            subject.c_native_profile("#if A && B\n#endif\n", "fixture")
        with self.assertRaisesRegex(ValueError, "unterminated"):
            subject.c_native_profile("#ifdef A\n", "fixture")
        with self.assertRaisesRegex(ValueError, "exactly once"):
            subject.c_define("#define PAM_LIMIT 1\n#define PAM_LIMIT 2\n", "LIMIT", "fixture")
        with self.assertRaisesRegex(ValueError, "literal integer product"):
            subject.c_define("#define PAM_LIMIT (1 << 4)\n", "LIMIT", "fixture")

    def test_kotlin_parser_accepts_final_semicolon(self):
        parsed = subject.kotlin_entries(
            "enum class PropKey(val value: Int) {\n FIRST(1),\n LAST(2);\n}",
            "PropKey",
        )
        self.assertEqual([1, 2], sorted(parsed))

    def test_rejects_missing_unknown_and_renamed_entries(self):
        authority = {1: subject.Entry("FirstValue", 1), 2: subject.Entry("SecondValue", 2)}
        with self.assertRaisesRegex(ValueError, "missing IDs"):
            subject.compare(authority, {1: subject.Entry("FIRST_VALUE", 1)}, "fixture", exact=True)
        with self.assertRaisesRegex(ValueError, "unknown IDs"):
            subject.compare(authority, {
                1: subject.Entry("FIRST_VALUE", 1),
                2: subject.Entry("SECOND_VALUE", 2),
                3: subject.Entry("THIRD_VALUE", 3),
            }, "fixture", exact=True)
        with self.assertRaisesRegex(ValueError, "name mismatches"):
            subject.compare(authority, {
                1: subject.Entry("WRONG_VALUE", 1),
                2: subject.Entry("SECOND_VALUE", 2),
            }, "fixture", exact=True)

    def test_extension_tables_follow_the_closed_core(self):
        self.assertEqual((3, 1000), subject.table_ceilings({1, 2, 3}, 543, 1001, "fixture"))
        self.assertEqual((2, 1002), subject.table_ceilings({1, 2, 1001, 1002}, 543, 1001, "fixture"))
        with self.assertRaisesRegex(ValueError, "core table"):
            subject.table_ceilings({1, 2, 544}, 543, 1001, "fixture")
        with self.assertRaisesRegex(ValueError, "extension table"):
            subject.table_ceilings({1, 1002}, 543, 1001, "fixture")

    def test_rejects_duplicate_ids_and_names(self):
        with self.assertRaisesRegex(ValueError, "duplicates protocol ID"):
            subject.php_entries("case First = 1;\ncase Second = 1;", "fixture")
        with self.assertRaisesRegex(ValueError, "duplicates protocol name"):
            subject.php_entries("case FirstValue = 1;\ncase first_value = 2;", "fixture")

    def test_numeric_limits_accept_literal_products_and_reject_code(self):
        self.assertEqual(
            16_777_216,
            subject.numeric_expression("16 * 1024 * 1024", "limit"),
        )
        self.assertEqual(1_048_576, subject.numeric_expression("1_048_576", "limit"))
        with self.assertRaisesRegex(ValueError, "literal integer product"):
            subject.numeric_expression("1024 + 1024", "limit")
        with self.assertRaisesRegex(ValueError, "exactly once"):
            subject.constant(
                "const val LIMIT = 1\nconst val LIMIT = 2",
                r"LIMIT = (\d+)",
                "limit",
            )


if __name__ == "__main__":
    unittest.main()
