// Native tree encoder for the PAM Native PHP runtime (Android and iOS).
//
// A byte-for-byte port of Pam\Native\Internal\TreeEncoder's frame writer:
// it walks the Element tree the PHP renderer produced, assigns the same
// stable node ids (XXH3 of the identity path), encodes the same property
// values, and writes the same PNT1 full frames and PNP1 patches against the
// tree it committed last. The PHP class delegates to it when the host
// registers these functions; the PHP implementation stays the reference
// (packages/native/tests/native_encoder_equivalence.php compares both).
//
// Like the PHP encoder, it caches the encoded subtree of each keyed, DOM or
// reusable element by path, and the patch skips the subtrees the last frame
// emitted, so a frame costs what changed, not the tree size (#702): a full
// walk cost ~0.35-0.56 us per node and frame on the host. It also keeps the
// encoded bytes of large values (a packed NativeList) by the PHP string they
// came from: see kSharedValueBytes.

#include "pam_tree_encoder.h"

#include <algorithm>
#include <cmath>
#include <cstdio>
#include <cstdint>
#include <cstring>
#include <memory>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>

#include "php.h"
#include "zend_enum.h"
#include "zend_exceptions.h"
#include "zend_interfaces.h"
#include "ext/spl/spl_exceptions.h"
#define XXH_INLINE_ALL 1
#include "ext/hash/xxhash/xxhash.h"

// A named namespace (not anonymous): the iOS bridge compiles this file into
// its own translation unit, next to its own helpers.
namespace pam_tree_encoder_detail {

constexpr std::size_t kMaxNodes = 100'000;
constexpr std::size_t kMaxValueBytes = 1'048'576;

// Values from this size up are encoded once and shared between frames while
// they come from the same PHP string. A packed NativeList of 10,000 rows is
// ~320 KB that a component passes again on every render (PackedLists): it
// is neither copied per render nor compared byte by byte in the patch.
constexpr std::size_t kSharedValueBytes = 4096;

// One encoded property value (tag and payload). A large value is shared
// with the frames that encoded the same PHP string (kSharedValueBytes).
struct WireValue {
    std::string bytes;
    std::shared_ptr<const std::string> shared;

    WireValue() = default;
    explicit WireValue(std::string value) : bytes(std::move(value)) {}

    std::string_view view() const { return shared ? std::string_view(*shared) : std::string_view(bytes); }
    std::size_t size() const { return shared ? shared->size() : bytes.size(); }
    bool operator==(const WireValue& other) const {
        if (shared && shared == other.shared) return true;
        return view() == other.view();
    }
};

using WireProperty = std::pair<std::uint16_t, WireValue>;

struct NodeRecord {
    std::uint64_t id = 0;
    std::uint64_t parent = 0;
    std::uint32_t index = 0;
    std::uint8_t kind = 0;
    // Encoded property values in wire order (key, tagged value bytes).
    std::vector<WireProperty> values;
};

struct Encoder;
struct Subtree;

// One entry of a subtree in frame order: a node of the subtree itself, or a
// nested subtree (TreeEncoder's EncodedNode and SubtreeReference). A nested
// subtree whose root sits elsewhere than where it was encoded carries that
// root as placed here ($placed); see root_of().
struct Item {
    NodeRecord node;
    std::shared_ptr<Subtree> sub;
    bool placed = false;
};

// TreeEncoder's EncodedSubtree: the encoded nodes of a cacheable element
// (keyed, DOM, reusable or the root) under one path, own root first. While a
// frame holds it, it stays in Encoder::subtrees, so the same element under
// the same path in a later frame is written again without walking it, and a
// subtree the last frame emitted is skipped by the patch.
struct Subtree : std::enable_shared_from_this<Subtree> {
    std::vector<Item> items;
    std::size_t count = 0;           // nodes, nested ones included
    zval callbacks;                  // "id:kind" => callback, or UNDEF when none
    std::int64_t window_stamp = -1;  // window generation of a windowed list inside, or -1
    std::uint64_t emitting = 0;      // last encode attempt that emitted it
    // Cache key while registered: a reference to the element keeps its
    // address from being reused by another object.
    Encoder* owner = nullptr;
    zend_object* element = nullptr;
    std::string path;

    Subtree() { ZVAL_UNDEF(&callbacks); }
    Subtree(const Subtree&) = delete;
    Subtree& operator=(const Subtree&) = delete;
    ~Subtree();
};

// The node an item writes: its own, or its subtree's root as placed.
inline const NodeRecord& root_of(const Item& item) {
    return item.sub && !item.placed ? item.sub->items[0].node : item.node;
}

struct ElementLayout {
    zend_class_entry* element = nullptr;
    zend_class_entry* binary = nullptr;
    std::uint32_t kind = 0;
    std::uint32_t properties = 0;
    std::uint32_t children = 0;
    std::uint32_t events = 0;
    std::uint32_t element_key = 0;
    std::uint32_t dom_identity = 0;
    std::uint32_t identity_slot = 0;
    std::uint32_t encoded_properties = 0;
    std::uint32_t reusable = 0;
    std::uint32_t binary_bytes = 0;
    std::uint32_t lazy_rows = 0;
    zend_class_entry* lazy = nullptr;
    std::uint32_t lazy_keys = 0;
    std::uint32_t lazy_window = 0;
    bool ready = false;
};

struct StringHash {
    using is_transparent = void;
    std::size_t operator()(std::string_view value) const noexcept {
        return static_cast<std::size_t>(XXH3_64bits(value.data(), value.size()));
    }
};

struct Encoder {
    zval event_properties;  // array<int EventKind, int PropKey>
    zval refresh_hosted;    // Closure(Element): Element
    zval encode_property;   // Closure(mixed): string (reference encoder, throws)
    zval event_property;    // Closure(int): never (unknown event kinds)
    zval require_extension; // Closure(int $id, bool $event): void (throws when undeclared), or undef
    std::unordered_set<zend_long> refresh_kinds;

    struct KnownIdentity {
        std::uint64_t id;
        bool owner;  // id_identities[id] is this identity (no hash collision)
    };
    std::unordered_map<std::string, KnownIdentity, StringHash, std::equal_to<>> identity_ids;
    std::string identity;  // scratch buffer
    std::unordered_map<std::uint64_t, std::string> id_identities;

    bool has_previous = false;
    std::uint64_t previous_root = 0;
    // The committed frame: its root reference, and its nodes by id (they
    // live in the subtrees that reference holds).
    std::shared_ptr<Item> tree;
    std::unordered_map<std::uint64_t, const NodeRecord*> committed;
    // Subtree cache (TreeEncoder::$subtreeCache): per element, the subtrees
    // of its last paths (TreeEncoder::SUBTREE_PATHS_PER_ELEMENT, newest
    // last) that a frame still holds.
    struct Paths {
        Subtree* newest[2] = {nullptr, nullptr};
    };
    std::unordered_map<zend_object*, Paths> subtrees;
    std::uint64_t attempts = 0;  // encode attempts so far
    std::uint64_t emitted = 0;   // the attempt the committed frame came from, 0 when none
    // TextScalePolicy the cached subtrees were encoded with.
    bool cached_scale_active = false;
    double cached_scale[3] = {0.0, 0.0, 0.0};
    zval last_root;       // strong reference: the object cannot be reused
    zval last_callbacks;

    // Windowed lists (TreeEncoder::windowFor/extendWindow): materialized
    // [start, end) row ranges by list path, and per windowed list node its
    // path and row id => index.
    struct Window {
        zend_long virtual_list = -1;
        zend_long placeholder = -1;
        zend_long windowed = -1;
        zend_long horizontal = -1;
        zend_long initial_index = -1;
        zend_long sticky = -1;
        zend_long full_span = -1;
        std::size_t min_rows = 96;
        std::size_t initial_rows = 48;
        std::size_t margin_rows = 64;
        zend_long view_kind = -1;
        zend_long num_columns = -1;
        zend_long placeholder_rows = -1;
        zend_long section = -1;
    } window;
    // TextScalePolicy (TreeEncoder::encodeNode): Text/Input without their
    // own maximum font scale get the policy's cap for their font size.
    struct TextScale {
        bool active = false;
        double maximum = 0.0;
        double display = 0.0;
        double display_font_size = 18.0;
        zend_long text_kind = -1;
        zend_long input_kind = -1;
        zend_long font_size = -1;
        zend_long max_font_scale = -1;
        zend_long allow_font_scaling = -1;
    } text_scale;
    std::unordered_map<std::string, std::vector<std::pair<zend_long, zend_long>>> window_ranges;
    struct WindowList {
        std::string path;
        bool sized = false;  // planned by its PHP ListWindow (windowSize)
        std::unordered_map<std::uint64_t, zend_long> rows;
    };
    std::unordered_map<std::uint64_t, WindowList> window_lists;
    std::uint64_t window_generation = 0;
    std::uint64_t encoded_generation = 0;

    // Large encoded values by the PHP string they were encoded from. The
    // entry holds a reference to that string, so its address cannot be
    // reused by another string while the entry lives, and a string with
    // more than one reference is never changed in place. Entries the
    // committed frame did not use are dropped after each commit.
    struct SharedValue {
        zend_string* source = nullptr;
        char tag = 0;  // wire tag, or 0 when the source is the encoded value
        std::uint64_t used = 0;
        std::shared_ptr<const std::string> bytes;
    };
    std::unordered_map<const zend_string*, SharedValue> shared_values;
    std::uint64_t shared_generation = 0;

    // Per frame.
    std::unordered_set<std::uint64_t> ids;
    std::vector<Item>* items = nullptr;  // where encode_node() appends
    std::vector<Subtree*> built;         // subtrees this frame encoded
    std::size_t windowed_lists = 0;
    zval callbacks;
    std::size_t node_count = 0;
};

Subtree::~Subtree() {
    if (owner != nullptr) {
        auto at = owner->subtrees.find(element);
        if (at != owner->subtrees.end()) {
            Subtree** newest = at->second.newest;
            if (newest[1] == this) newest[1] = nullptr;
            if (newest[0] == this) {
                newest[0] = newest[1];
                newest[1] = nullptr;
            }
            if (newest[0] == nullptr) owner->subtrees.erase(at);
        }
    }
    if (element != nullptr) OBJ_RELEASE(element);
    zval_ptr_dtor(&callbacks);
}

Subtree* cached_subtree(Encoder& encoder, zend_object* element, const std::string& path) {
    auto at = encoder.subtrees.find(element);
    if (at == encoder.subtrees.end()) return nullptr;
    for (Subtree* subtree : at->second.newest) {
        if (subtree != nullptr && subtree->path == path) return subtree;
    }
    return nullptr;
}

// Registers a subtree of the committed frame under its element and path. A
// retained element shown again under a new path keeps only its 2 newest
// paths (TreeEncoder::SUBTREE_PATHS_PER_ELEMENT).
void remember(Encoder& encoder, Subtree& subtree) {
    Subtree** newest = encoder.subtrees[subtree.element].newest;
    if (newest[1] != nullptr && newest[1]->path == subtree.path) {
        newest[1]->owner = nullptr;
        newest[1] = nullptr;
    } else if (newest[0] != nullptr && newest[0]->path == subtree.path) {
        newest[0]->owner = nullptr;
        newest[0] = newest[1];
        newest[1] = nullptr;
    }
    if (newest[0] == nullptr) {
        newest[0] = &subtree;
    } else if (newest[1] == nullptr) {
        newest[1] = &subtree;
    } else {
        newest[0]->owner = nullptr;
        newest[0] = newest[1];
        newest[1] = &subtree;
    }
    subtree.owner = &encoder;
}

// Drops every cache registration (the subtrees stay valid for the frames
// that hold them).
void forget_subtrees(Encoder& encoder) {
    for (auto& [element, paths] : encoder.subtrees) {
        for (Subtree* subtree : paths.newest) {
            if (subtree != nullptr) subtree->owner = nullptr;
        }
    }
    encoder.subtrees.clear();
}

// The nodes of a subtree after its own root, in frame order.
template <typename Visit>
void each_node_below(const Subtree& subtree, Visit& visit) {
    const auto& items = subtree.items;
    for (std::size_t i = 1; i < items.size(); ++i) {
        visit(root_of(items[i]));
        if (items[i].sub) each_node_below(*items[i].sub, visit);
    }
}

// Every node of a subtree reference in frame order, its root as placed
// (TreeEncoder::flatten()).
template <typename Visit>
void each_node(const Item& reference, Visit visit) {
    visit(root_of(reference));
    each_node_below(*reference.sub, visit);
}

ElementLayout layout;
std::unordered_map<zend_long, std::unique_ptr<Encoder>> encoders;
zend_long next_handle = 1;

void put_u16(std::string& out, std::uint32_t value) {
    out.push_back(static_cast<char>(value & 0xFF));
    out.push_back(static_cast<char>((value >> 8) & 0xFF));
}

void put_u32(std::string& out, std::uint32_t value) {
    for (int shift = 0; shift < 32; shift += 8) out.push_back(static_cast<char>((value >> shift) & 0xFF));
}

void put_u64(std::string& out, std::uint64_t value) {
    for (int shift = 0; shift < 64; shift += 8) out.push_back(static_cast<char>((value >> shift) & 0xFF));
}

// PCRE's UTF-8 validity (preg_match('//u')): no overlongs, no surrogates,
// nothing above U+10FFFF.
bool valid_utf8(const unsigned char* s, std::size_t length) {
    std::size_t i = 0;
    while (i < length) {
        const unsigned char c = s[i];
        if (c < 0x80) {
            ++i;
            continue;
        }
        std::size_t need;
        std::uint32_t code;
        if (c >= 0xC2 && c <= 0xDF) {
            need = 1;
            code = c & 0x1F;
        } else if (c >= 0xE0 && c <= 0xEF) {
            need = 2;
            code = c & 0x0F;
        } else if (c >= 0xF0 && c <= 0xF4) {
            need = 3;
            code = c & 0x07;
        } else {
            return false;
        }
        if (length - i <= need) return false;
        for (std::size_t k = 1; k <= need; ++k) {
            const unsigned char next = s[i + k];
            if ((next & 0xC0) != 0x80) return false;
            code = (code << 6) | (next & 0x3F);
        }
        if ((need == 2 && code < 0x800) || (need == 3 && (code < 0x10000 || code > 0x10FFFF))) return false;
        if (code >= 0xD800 && code <= 0xDFFF) return false;
        i += need + 1;
    }
    return true;
}

void throw_logic(const std::string& message) {
    zend_throw_exception(spl_ce_LogicException, message.c_str(), 0);
}

void throw_invalid(const char* message) {
    zend_throw_exception(spl_ce_InvalidArgumentException, message, 0);
}

bool resolve_layout() {
    if (layout.ready) return true;
    zend_string* element_name = zend_string_init("Pam\\Native\\Element", sizeof("Pam\\Native\\Element") - 1, 0);
    zend_string* binary_name =
        zend_string_init("Pam\\Native\\Internal\\BinaryValue", sizeof("Pam\\Native\\Internal\\BinaryValue") - 1, 0);
    layout.element = zend_lookup_class(element_name);
    layout.binary = zend_lookup_class(binary_name);
    zend_string_release(element_name);
    zend_string_release(binary_name);
    if (layout.element == nullptr || layout.binary == nullptr) return false;
    auto offset = [](zend_class_entry* ce, const char* name, std::uint32_t& out) {
        auto* info = static_cast<zend_property_info*>(
            zend_hash_str_find_ptr(&ce->properties_info, name, std::strlen(name)));
        if (info == nullptr || (info->flags & ZEND_ACC_STATIC)) return false;
        out = info->offset;
        return true;
    };
    layout.ready = offset(layout.element, "kind", layout.kind)
        && offset(layout.element, "properties", layout.properties)
        && offset(layout.element, "children", layout.children)
        && offset(layout.element, "events", layout.events)
        && offset(layout.element, "elementKey", layout.element_key)
        && offset(layout.element, "domIdentity", layout.dom_identity)
        && offset(layout.element, "identitySlot", layout.identity_slot)
        && offset(layout.element, "encodedProperties", layout.encoded_properties)
        && offset(layout.element, "reusable", layout.reusable)
        && offset(layout.binary, "bytes", layout.binary_bytes)
        && offset(layout.element, "lazyRows", layout.lazy_rows);
    if (layout.ready) {
        zend_string* lazy_name =
            zend_string_init("Pam\\Native\\Internal\\LazyRows", sizeof("Pam\\Native\\Internal\\LazyRows") - 1, 0);
        layout.lazy = zend_lookup_class(lazy_name);
        zend_string_release(lazy_name);
        layout.ready = layout.lazy != nullptr && offset(layout.lazy, "keys", layout.lazy_keys)
            && offset(layout.lazy, "window", layout.lazy_window);
    }
    return layout.ready;
}

inline zval* prop(zend_object* object, std::uint32_t offset) {
    zval* value = OBJ_PROP(object, offset);
    ZVAL_DEREF(value);
    return value;
}

inline zend_long element_kind(zend_object* element) {
    zval* kind = prop(element, layout.kind);
    if (Z_TYPE_P(kind) != IS_OBJECT) return -1;
    zval* value = zend_enum_fetch_case_value(Z_OBJ_P(kind));
    return Z_TYPE_P(value) == IS_LONG ? Z_LVAL_P(value) : -1;
}

inline zend_string* nullable_string(zend_object* element, std::uint32_t offset) {
    zval* value = prop(element, offset);
    return Z_TYPE_P(value) == IS_STRING ? Z_STR_P(value) : nullptr;
}

// Encodes one property value exactly like TreeEncoder::encodeProperty().
bool encode_value(Encoder& encoder, zval* value, std::string& out) {
    out.clear();
    switch (Z_TYPE_P(value)) {
        case IS_STRING: {
            zend_string* text = Z_STR_P(value);
            if (!valid_utf8(reinterpret_cast<const unsigned char*>(ZSTR_VAL(text)), ZSTR_LEN(text))) {
                throw_invalid("Text properties must contain valid UTF-8.");
                return false;
            }
            if (ZSTR_LEN(text) > kMaxValueBytes) {
                throw_invalid("Wire values cannot exceed one megabyte.");
                return false;
            }
            out.reserve(5 + ZSTR_LEN(text));
            out.push_back('\x01');
            put_u32(out, static_cast<std::uint32_t>(ZSTR_LEN(text)));
            out.append(ZSTR_VAL(text), ZSTR_LEN(text));
            return true;
        }
        case IS_LONG:
            out.push_back('\x02');
            put_u64(out, static_cast<std::uint64_t>(Z_LVAL_P(value)));
            return true;
        case IS_DOUBLE: {
            const double number = Z_DVAL_P(value);
            if (!std::isfinite(number)) {
                throw_invalid("Floating properties must be finite.");
                return false;
            }
            std::uint64_t bits;
            std::memcpy(&bits, &number, sizeof(bits));
            out.push_back('\x03');
            put_u64(out, bits);
            return true;
        }
        case IS_TRUE:
            out.assign("\x04\x01", 2);
            return true;
        case IS_FALSE:
            out.assign("\x04\x00", 2);
            return true;
        case IS_OBJECT:
            if (Z_OBJCE_P(value) == layout.binary) {
                zval* bytes = prop(Z_OBJ_P(value), layout.binary_bytes);
                if (Z_TYPE_P(bytes) != IS_STRING) break;
                if (Z_STRLEN_P(bytes) > kMaxValueBytes) {
                    throw_invalid("Wire values cannot exceed one megabyte.");
                    return false;
                }
                out.reserve(5 + Z_STRLEN_P(bytes));
                out.push_back('\x05');
                put_u32(out, static_cast<std::uint32_t>(Z_STRLEN_P(bytes)));
                out.append(Z_STRVAL_P(bytes), Z_STRLEN_P(bytes));
                return true;
            }
            break;
        default:
            break;
    }
    // Anything else: the PHP reference encoder decides (and throws).
    zval result;
    if (call_user_function(nullptr, nullptr, &encoder.encode_property, &result, 1, value) != SUCCESS
        || EG(exception)) {
        zval_ptr_dtor(&result);
        return false;
    }
    if (Z_TYPE(result) == IS_STRING) out.assign(Z_STRVAL(result), Z_STRLEN(result));
    zval_ptr_dtor(&result);
    return true;
}

// The bytes this encoder already encoded from `source` with `tag`, for this
// frame too.
bool reuse_shared(Encoder& encoder, zend_string* source, char tag, WireValue& out) {
    auto at = encoder.shared_values.find(source);
    if (at == encoder.shared_values.end() || at->second.tag != tag) return false;
    at->second.used = encoder.shared_generation;
    out.shared = at->second.bytes;
    return true;
}

void share(Encoder& encoder, zend_string* source, char tag, std::string encoded, WireValue& out) {
    out.shared = std::make_shared<const std::string>(std::move(encoded));
    auto [at, inserted] = encoder.shared_values.try_emplace(source);
    if (inserted) at->second.source = zend_string_copy(source);
    at->second.tag = tag;
    at->second.used = encoder.shared_generation;
    at->second.bytes = out.shared;
}

// Keeps the entries this frame encoded or that the committed tree holds
// (a reused subtree keeps its values without encoding them again).
void prune_shared(Encoder& encoder, bool all = false) {
    for (auto it = encoder.shared_values.begin(); it != encoder.shared_values.end();) {
        if (!all && (it->second.used == encoder.shared_generation || it->second.bytes.use_count() > 1)) {
            ++it;
            continue;
        }
        zend_string_release(it->second.source);
        it = encoder.shared_values.erase(it);
    }
}

// encode_value() into a WireValue: strings and BinaryValue bytes from
// kSharedValueBytes up are validated and encoded once per PHP string.
bool encode_wire_value(Encoder& encoder, zval* value, WireValue& out) {
    zend_string* source = nullptr;
    char tag = 0;
    if (Z_TYPE_P(value) == IS_STRING) {
        source = Z_STR_P(value);
        tag = '\x01';
    } else if (Z_TYPE_P(value) == IS_OBJECT && Z_OBJCE_P(value) == layout.binary) {
        zval* bytes = prop(Z_OBJ_P(value), layout.binary_bytes);
        if (Z_TYPE_P(bytes) == IS_STRING) {
            source = Z_STR_P(bytes);
            tag = '\x05';
        }
    }
    if (source == nullptr || ZSTR_LEN(source) < kSharedValueBytes) return encode_value(encoder, value, out.bytes);
    if (reuse_shared(encoder, source, tag, out)) return true;
    std::string encoded;
    if (!encode_value(encoder, value, encoded)) return false;
    share(encoder, source, tag, std::move(encoded), out);
    return true;
}

zend_object* refresh_hosted(Encoder& encoder, zend_object* element, zval* holder) {
    if (encoder.refresh_kinds.empty() || !encoder.refresh_kinds.count(element_kind(element))) return element;
    zval argument;
    ZVAL_OBJ(&argument, element);
    if (call_user_function(nullptr, nullptr, &encoder.refresh_hosted, holder, 1, &argument) != SUCCESS
        || EG(exception) || Z_TYPE_P(holder) != IS_OBJECT) {
        return nullptr;
    }
    return Z_OBJ_P(holder);
}

bool reserve_id(Encoder& encoder, std::uint64_t id, std::string_view identity, std::string_view path) {
    auto existing = encoder.id_identities.find(id);
    if (id == 0 || !encoder.ids.insert(id).second
        || (existing != encoder.id_identities.end() && existing->second != identity)) {
        throw_logic("Element identity collision at " + std::string(path) + "; assign a unique key.");
        return false;
    }
    if (existing == encoder.id_identities.end()) encoder.id_identities.emplace(id, std::string(identity));
    return true;
}

bool node_id(Encoder& encoder, std::string_view path, zend_string* dom, zend_long kind, std::uint64_t& id) {
    std::string& identity = encoder.identity;
    identity.clear();
    if (dom == nullptr) {
        identity.append(path);
    } else {
        identity.append("dom:", 4);
        identity.append(ZSTR_VAL(dom), ZSTR_LEN(dom));
    }
    identity.push_back('|');
    char digits[24];
    const int written = snprintf(digits, sizeof(digits), ZEND_LONG_FMT, kind);
    identity.append(digits, static_cast<std::size_t>(written));
    auto known = encoder.identity_ids.find(std::string_view(identity));
    if (known != encoder.identity_ids.end()) {
        id = known->second.id;
        if (known->second.owner) {
            // Fast path: this identity owns its id, only a duplicate in this
            // frame can collide.
            if (id == 0 || !encoder.ids.insert(id).second) {
                throw_logic("Element identity collision at " + std::string(path) + "; assign a unique key.");
                return false;
            }
            return true;
        }
        return reserve_id(encoder, id, identity, path);
    }
    // Top 60 bits of the XXH3-64 digest, as TreeEncoder::nodeId().
    id = (XXH3_64bits(identity.data(), identity.size()) >> 4) & 0x0FFFFFFFFFFFFFFFULL;
    auto owner = encoder.id_identities.find(id);
    encoder.identity_ids.emplace(identity, Encoder::KnownIdentity{id, owner == encoder.id_identities.end() || owner->second == identity});
    return reserve_id(encoder, id, identity, path);
}

bool encode_node(Encoder& encoder, zend_object* element, std::uint64_t id, std::uint64_t parent,
                 std::uint32_t index, std::string& path);

using Ranges = std::vector<std::pair<zend_long, zend_long>>;

bool covers(const Ranges& ranges, zend_long start, zend_long end) {
    for (const auto& [from, to] : ranges) {
        if (from <= start && to >= end) return true;
    }
    return false;
}

Ranges add_range(Ranges ranges, zend_long start, zend_long end) {
    ranges.emplace_back(start, end);
    std::stable_sort(ranges.begin(), ranges.end(), [](const auto& a, const auto& b) { return a.first < b.first; });
    Ranges merged;
    for (const auto& [from, to] : ranges) {
        if (!merged.empty() && from <= merged.back().second) {
            merged.back().second = std::max(merged.back().second, to);
        } else {
            merged.emplace_back(from, to);
        }
    }
    return merged;
}

Ranges clip_ranges(const Ranges& ranges, zend_long start, zend_long end) {
    Ranges clipped;
    for (const auto& [from, to] : ranges) {
        const zend_long a = std::max(from, start);
        const zend_long b = std::min(to, end);
        if (a < b) clipped.emplace_back(a, b);
    }
    return clipped;
}

bool in_ranges(const Ranges& ranges, zend_long index) {
    for (const auto& [from, to] : ranges) {
        if (index >= from && index < to) return true;
    }
    return false;
}

inline bool property_is_true(zend_object* element, zend_long key) {
    zval* properties = prop(element, layout.properties);
    if (key < 0 || Z_TYPE_P(properties) != IS_ARRAY) return false;
    zval* value = zend_hash_index_find(Z_ARRVAL_P(properties), static_cast<zend_ulong>(key));
    return value != nullptr && Z_TYPE_P(value) == IS_TRUE;
}

inline bool has_property(zend_object* element, zend_long key) {
    zval* properties = prop(element, layout.properties);
    if (key < 0 || Z_TYPE_P(properties) != IS_ARRAY) return false;
    return zend_hash_index_find(Z_ARRVAL_P(properties), static_cast<zend_ulong>(key)) != nullptr;
}

// (int) ($properties[ListNumColumns] ?? 1), as TreeEncoder::encodeNode().
inline zend_long list_columns(Encoder& encoder, zend_object* list) {
    zval* properties = prop(list, layout.properties);
    if (encoder.window.num_columns < 0 || Z_TYPE_P(properties) != IS_ARRAY) return 1;
    zval* value = zend_hash_index_find(Z_ARRVAL_P(properties), static_cast<zend_ulong>(encoder.window.num_columns));
    return value == nullptr ? 1 : zval_get_long(value);
}

// TreeEncoder::windowFor(): the materialized ranges of a long vertical list,
// or the ranges a `windowSize` list's ListWindow plans ($sized). Null with
// EG(exception) set when that window threw.
const Ranges* window_for(Encoder& encoder, zend_object* list, const std::string& path, std::uint64_t id, bool& sized) {
    sized = false;
    if (encoder.window.virtual_list < 0 || element_kind(list) != encoder.window.virtual_list) return nullptr;
    std::size_t rows = 0;
    zval* lazy = prop(list, layout.lazy_rows);
    zval* planner = Z_TYPE_P(lazy) == IS_OBJECT ? prop(Z_OBJ_P(lazy), layout.lazy_window) : nullptr;
    if (planner != nullptr && Z_TYPE_P(planner) == IS_OBJECT) {
        zval list_id, list_value, result;
        ZVAL_LONG(&list_id, static_cast<zend_long>(id));
        ZVAL_OBJ(&list_value, list);
        zend_call_method_with_2_params(Z_OBJ_P(planner), Z_OBJCE_P(planner), nullptr, "ranges", &result, &list_id, &list_value);
        if (EG(exception) || Z_TYPE(result) != IS_ARRAY) {
            zval_ptr_dtor(&result);
            return nullptr;
        }
        Ranges ranges;
        zval* range;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL(result), range) {
            if (Z_TYPE_P(range) != IS_ARRAY) continue;
            zval* from = zend_hash_index_find(Z_ARRVAL_P(range), 0);
            zval* to = zend_hash_index_find(Z_ARRVAL_P(range), 1);
            if (from != nullptr && to != nullptr) ranges.emplace_back(zval_get_long(from), zval_get_long(to));
        } ZEND_HASH_FOREACH_END();
        zval_ptr_dtor(&result);
        sized = true;
        auto& stored = encoder.window_ranges[path];
        stored = std::move(ranges);
        return &stored;
    }
    if (Z_TYPE_P(lazy) == IS_OBJECT) {
        zval* keys = prop(Z_OBJ_P(lazy), layout.lazy_keys);
        rows = Z_TYPE_P(keys) == IS_ARRAY ? zend_hash_num_elements(Z_ARRVAL_P(keys)) : 0;
    } else {
        zval* children = prop(list, layout.children);
        rows = Z_TYPE_P(children) == IS_ARRAY ? zend_hash_num_elements(Z_ARRVAL_P(children)) : 0;
    }
    if (rows <= encoder.window.min_rows) return nullptr;
    if (property_is_true(list, encoder.window.horizontal)) return nullptr;
    auto at = encoder.window_ranges.find(path);
    if (at == encoder.window_ranges.end()) {
        Ranges ranges{{0, static_cast<zend_long>(encoder.window.initial_rows)}};
        zval* properties = prop(list, layout.properties);
        zval* initial = encoder.window.initial_index >= 0 && Z_TYPE_P(properties) == IS_ARRAY
            ? zend_hash_index_find(Z_ARRVAL_P(properties), static_cast<zend_ulong>(encoder.window.initial_index))
            : nullptr;
        if (initial != nullptr && Z_TYPE_P(initial) == IS_LONG && Z_LVAL_P(initial) > 0) {
            // A past-the-end index (a "start at the end" request) means the
            // last row, as the native list clamps it.
            const zend_long index = std::min<zend_long>(Z_LVAL_P(initial), static_cast<zend_long>(rows) - 1);
            ranges = add_range(
                ranges,
                std::max<zend_long>(0, index - static_cast<zend_long>(encoder.window.margin_rows)),
                index + static_cast<zend_long>(encoder.window.initial_rows));
        }
        at = encoder.window_ranges.emplace(path, std::move(ranges)).first;
    }
    return &at->second;
}

inline bool deferrable(Encoder& encoder, zend_object* row) {
    zval* children = prop(row, layout.children);
    return Z_TYPE_P(children) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(children)) > 0
        && !property_is_true(row, encoder.window.sticky) && !property_is_true(row, encoder.window.full_span);
}

// extra_key >= 0 adds that property as true (ListWindowed / ListPlaceholder);
// a placeholder (no events) never uses template-encoded values, a windowed
// list neither (TreeEncoder::encodeNode / encodePlaceholder).
constexpr zend_long kExtensionBase = 1001;

// RendererContract::requireProperty()/requireEvent() for an extension ID
// (TreeEncoder::encodeNode): false with the exception set when undeclared.
bool require_extension(Encoder& encoder, zend_long value, bool event) {
    if (Z_TYPE(encoder.require_extension) != IS_OBJECT) return true;
    zval arguments[2], ignored;
    ZVAL_LONG(&arguments[0], value);
    ZVAL_BOOL(&arguments[1], event);
    const bool called = call_user_function(nullptr, nullptr, &encoder.require_extension, &ignored, 2, arguments) == SUCCESS;
    zval_ptr_dtor(&ignored);
    return called && !EG(exception);
}

bool encode_properties_unchecked(Encoder& encoder, zend_object* element, std::uint64_t id, NodeRecord& record,
                                 zend_long extra_key, bool with_events);

bool encode_properties(Encoder& encoder, zend_object* element, std::uint64_t id, NodeRecord& record,
                       zend_long extra_key = -1, bool with_events = true) {
    if (with_events) {
        zval* events = prop(element, layout.events);
        if (Z_TYPE_P(events) == IS_ARRAY) {
            zend_ulong kind;
            zend_string* string_key;
            zval* callback;
            ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(events), kind, string_key, callback) {
                (void) callback;
                if (string_key == nullptr && static_cast<zend_long>(kind) >= kExtensionBase
                    && !require_extension(encoder, static_cast<zend_long>(kind), true)) {
                    return false;
                }
            } ZEND_HASH_FOREACH_END();
        }
    }
    if (!encode_properties_unchecked(encoder, element, id, record, extra_key, with_events)) return false;
    if (with_events && !record.values.empty() && record.values.back().first >= kExtensionBase) {
        for (const auto& [key, value] : record.values) {
            if (key >= kExtensionBase && !require_extension(encoder, key, false)) return false;
        }
    }
    return true;
}

bool encode_properties_unchecked(Encoder& encoder, zend_object* element, std::uint64_t id, NodeRecord& record,
                                 zend_long extra_key, bool with_events) {
    zval* properties = prop(element, layout.properties);
    zval* events = prop(element, layout.events);
    static zval true_value = [] {
        zval value;
        ZVAL_TRUE(&value);
        return value;
    }();
    // Small per-node property lists: a reused buffer and linear lookups.
    static thread_local std::vector<std::pair<zend_long, zval*>> values;
    values.clear();
    if (Z_TYPE_P(properties) == IS_ARRAY) {
        zend_ulong key;
        zend_string* string_key;
        zval* value;
        ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(properties), key, string_key, value) {
            if (string_key != nullptr) continue;
            values.emplace_back(static_cast<zend_long>(key), value);
        } ZEND_HASH_FOREACH_END();
    }
    if (with_events && Z_TYPE_P(events) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(events)) > 0) {
        zend_ulong kind;
        zend_string* string_key;
        zval* callback;
        ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(events), kind, string_key, callback) {
            if (string_key != nullptr) continue;
            char key[48];
            const int length = snprintf(key, sizeof(key), "%llu:" ZEND_LONG_FMT,
                                             static_cast<unsigned long long>(id), static_cast<zend_long>(kind));
            Z_TRY_ADDREF_P(callback);
            zend_symtable_str_update(Z_ARRVAL(encoder.callbacks), key, static_cast<std::size_t>(length), callback);
            zval* property = zend_hash_index_find(Z_ARRVAL(encoder.event_properties), kind);
            if (property == nullptr || Z_TYPE_P(property) != IS_LONG) {
                zval argument, ignored;
                ZVAL_LONG(&argument, static_cast<zend_long>(kind));
                call_user_function(nullptr, nullptr, &encoder.event_property, &ignored, 1, &argument);
                zval_ptr_dtor(&ignored);
                return false;  // the reference encoder always throws here
            }
            const zend_long event_key = Z_LVAL_P(property);
            bool replaced = false;
            for (auto& entry : values) {
                if (entry.first == event_key) {
                    entry.second = &true_value;
                    replaced = true;
                    break;
                }
            }
            if (!replaced) values.emplace_back(event_key, &true_value);
        } ZEND_HASH_FOREACH_END();
    }

    // TextScalePolicy: the cap for this font size (TreeEncoder::encodeNode).
    static thread_local zval scale_cap;
    bool scale_capped = false;
    const auto& scale = encoder.text_scale;
    if (scale.active && scale.max_font_scale >= 0) {
        const zend_long kind = element_kind(element);
        if (kind == scale.text_kind || kind == scale.input_kind) {
            bool own_cap = false;
            bool scaling = true;
            double font_size = 14.0;
            for (const auto& [key, value] : values) {
                if (key == scale.max_font_scale) {
                    own_cap = true;
                } else if (key == scale.allow_font_scaling) {
                    scaling = Z_TYPE_P(value) != IS_FALSE;
                } else if (key == scale.font_size) {
                    if (Z_TYPE_P(value) == IS_LONG) font_size = static_cast<double>(Z_LVAL_P(value));
                    else if (Z_TYPE_P(value) == IS_DOUBLE) font_size = Z_DVAL_P(value);
                }
            }
            if (!own_cap && scaling) {
                double cap = scale.maximum;
                if (scale.display > 0.0 && font_size >= scale.display_font_size) {
                    cap = cap > 0.0 ? std::min(cap, scale.display) : scale.display;
                }
                if (cap > 0.0) {
                    ZVAL_DOUBLE(&scale_cap, std::max(1.0, cap));
                    values.emplace_back(scale.max_font_scale, &scale_cap);
                    scale_capped = true;
                }
            }
        }
    }

    if (extra_key >= 0) {
        bool replaced = false;
        for (auto& entry : values) {
            if (entry.first == extra_key) {
                entry.second = &true_value;
                replaced = true;
                break;
            }
        }
        if (!replaced) values.emplace_back(extra_key, &true_value);
    }

    // Wire values the template renderer already encoded for these exact
    // properties are used as they are (same order, same bytes).
    zval* cached = prop(element, layout.encoded_properties);
    if (extra_key < 0 && !scale_capped && Z_TYPE_P(cached) == IS_ARRAY && Z_TYPE_P(properties) == IS_ARRAY) {
        zval* source = zend_hash_index_find(Z_ARRVAL_P(cached), 0);
        zval* encoded = zend_hash_index_find(Z_ARRVAL_P(cached), 1);
        if (source != nullptr && encoded != nullptr && Z_TYPE_P(encoded) == IS_ARRAY
            && zend_is_identical(source, properties)) {
            record.values.reserve(zend_hash_num_elements(Z_ARRVAL_P(encoded)));
            zend_ulong key;
            zend_string* string_key;
            zval* value;
            ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(encoded), key, string_key, value) {
                if (string_key != nullptr || Z_TYPE_P(value) != IS_STRING) continue;
                if (Z_STRLEN_P(value) < kSharedValueBytes) {
                    record.values.emplace_back(static_cast<std::uint16_t>(key), std::string(Z_STRVAL_P(value), Z_STRLEN_P(value)));
                    continue;
                }
                WireValue& slot = record.values.emplace_back(static_cast<std::uint16_t>(key), WireValue()).second;
                if (!reuse_shared(encoder, Z_STR_P(value), 0, slot)) {
                    share(encoder, Z_STR_P(value), 0, std::string(Z_STRVAL_P(value), Z_STRLEN_P(value)), slot);
                }
            } ZEND_HASH_FOREACH_END();
            return true;
        }
    }

    std::stable_sort(values.begin(), values.end(),
                     [](const auto& a, const auto& b) { return a.first < b.first; });
    record.values.reserve(values.size());
    for (auto& [key, value] : values) {
        record.values.emplace_back(static_cast<std::uint16_t>(key), WireValue());
        if (!encode_wire_value(encoder, value, record.values.back().second)) return false;
    }
    return true;
}

// Writes the element's node and its children into encoder.items.
bool encode_node_body(Encoder& encoder, zend_object* element, std::uint64_t id, std::uint64_t parent,
                      std::uint32_t index, std::string& path) {
    if (++encoder.node_count > kMaxNodes) {
        throw_logic("Pam Native trees cannot exceed 100,000 nodes.");
        return false;
    }
    bool sized = false;
    const Ranges* window = window_for(encoder, element, path, id, sized);
    if (EG(exception)) return false;
    if (window != nullptr) ++encoder.windowed_lists;
    NodeRecord record;
    record.id = id;
    record.parent = parent;
    record.index = index;
    record.kind = static_cast<std::uint8_t>(element_kind(element));
    if (!encode_properties(encoder, element, id, record, window != nullptr ? encoder.window.windowed : -1)) return false;
    encoder.items->push_back(Item{std::move(record), nullptr});
    // window points into window_ranges (stable: no insertion below this list
    // can rehash it away... copy to be safe across nested lists).
    Ranges window_copy;
    if (window != nullptr) window_copy = *window;
    std::unordered_map<std::uint64_t, zend_long> row_indexes;

    zval* lazy_value = prop(element, layout.lazy_rows);
    zend_object* lazy = Z_TYPE_P(lazy_value) == IS_OBJECT ? Z_OBJ_P(lazy_value) : nullptr;
    zval* children = prop(element, layout.children);
    if (lazy == nullptr && (Z_TYPE_P(children) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(children)) == 0)) {
        return true;
    }

    // Only positional (unkeyed, non-DOM) segments can repeat ("kind:slot").
    std::unordered_set<std::string, StringHash, std::equal_to<>> positional;
    const std::size_t mark = path.size();
    std::string segment;

    auto encode_child = [&](zend_object* child_object, zend_ulong child_index) -> bool {
        zval holder;
        ZVAL_UNDEF(&holder);
        zend_object* child = refresh_hosted(encoder, child_object, &holder);
        if (child == nullptr) {
            zval_ptr_dtor(&holder);
            return false;
        }
        const zend_long child_kind = element_kind(child);
        zend_string* key = nullable_string(child, layout.element_key);
        zend_string* dom = nullable_string(child, layout.dom_identity);
        char digits[48];
        segment.clear();
        if (dom != nullptr) {
            segment.append("dom:", 4);
            segment.append(ZSTR_VAL(dom), ZSTR_LEN(dom));
        } else if (key != nullptr) {
            segment.append("key:", 4);
            segment.append(ZSTR_VAL(key), ZSTR_LEN(key));
        } else {
            segment.append(digits, static_cast<std::size_t>(snprintf(digits, sizeof(digits), ZEND_LONG_FMT ":", child_kind)));
            zval* slot = prop(child, layout.identity_slot);
            if (Z_TYPE_P(slot) == IS_STRING) {
                segment.append(Z_STRVAL_P(slot), Z_STRLEN_P(slot));
            } else if (Z_TYPE_P(slot) == IS_LONG) {
                segment.append(digits, static_cast<std::size_t>(snprintf(digits, sizeof(digits), ZEND_LONG_FMT, Z_LVAL_P(slot))));
            } else {
                segment.append(digits, static_cast<std::size_t>(snprintf(digits, sizeof(digits), ZEND_ULONG_FMT, child_index)));
            }
            if (!positional.insert(segment).second) {
                segment.assign(digits, static_cast<std::size_t>(snprintf(
                    digits, sizeof(digits), ZEND_LONG_FMT ":#" ZEND_ULONG_FMT, child_kind, child_index)));
                positional.insert(segment);
            }
        }
        path.push_back('/');
        path.append(segment);
        std::uint64_t child_id = 0;
        bool encoded = node_id(encoder, path, dom, child_kind, child_id);
        if (encoded && window != nullptr) {
            row_indexes[child_id] = static_cast<zend_long>(child_index);
            if (!in_ranges(window_copy, static_cast<zend_long>(child_index)) && deferrable(encoder, child)) {
                // TreeEncoder::encodePlaceholder(): the row root only.
                if (++encoder.node_count > kMaxNodes) {
                    throw_logic("Pam Native trees cannot exceed 100,000 nodes.");
                    encoded = false;
                } else {
                    NodeRecord placeholder;
                    placeholder.id = child_id;
                    placeholder.parent = id;
                    placeholder.index = static_cast<std::uint32_t>(child_index);
                    placeholder.kind = static_cast<std::uint8_t>(child_kind);
                    encoded = encode_properties(encoder, child, child_id, placeholder, encoder.window.placeholder, false);
                    if (encoded) encoder.items->push_back(Item{std::move(placeholder), nullptr});
                }
                path.resize(mark);
                zval_ptr_dtor(&holder);
                return encoded;
            }
        }
        encoded = encoded
            && encode_node(encoder, child, child_id, id, static_cast<std::uint32_t>(child_index), path);
        path.resize(mark);
        zval_ptr_dtor(&holder);
        return encoded;
    };

    // TreeEncoder::encodeRun(): a single-column windowed list sends each
    // run of rows outside the window as one View "rows:<start>" placeholder.
    // A `windowSize` list sizes each placeholder like its row instead.
    const bool runs = window != nullptr && !sized && list_columns(encoder, element) <= 1;
    zend_long run_start = -1;
    zend_long run_rows = 0;
    auto flush_run = [&]() -> bool {
        if (run_start < 0) return true;
        char digits[32];
        segment.assign("rows:", 5);
        segment.append(digits, static_cast<std::size_t>(snprintf(digits, sizeof(digits), ZEND_LONG_FMT, run_start)));
        path.push_back('/');
        path.append(segment);
        std::uint64_t child_id = 0;
        const bool identified = node_id(encoder, path, nullptr, encoder.window.view_kind, child_id);
        path.resize(mark);
        if (!identified) return false;
        row_indexes[child_id] = run_start;
        if (++encoder.node_count > kMaxNodes) {
            throw_logic("Pam Native trees cannot exceed 100,000 nodes.");
            return false;
        }
        NodeRecord placeholder;
        placeholder.id = child_id;
        placeholder.parent = id;
        placeholder.index = static_cast<std::uint32_t>(run_start);
        placeholder.kind = static_cast<std::uint8_t>(encoder.window.view_kind);
        placeholder.values.emplace_back(static_cast<std::uint16_t>(encoder.window.placeholder), std::string("\x04\x01", 2));
        if (run_rows > 1) {
            std::string rows("\x02", 1);
            put_u64(rows, static_cast<std::uint64_t>(run_rows));
            placeholder.values.emplace_back(static_cast<std::uint16_t>(encoder.window.placeholder_rows), std::move(rows));
        }
        encoder.items->push_back(Item{std::move(placeholder), nullptr});
        run_start = -1;
        return true;
    };
    auto join_run = [&](zend_long row) {
        if (run_start < 0) {
            run_start = row;
            run_rows = 0;
        }
        ++run_rows;
    };

    if (lazy == nullptr) {
        zend_ulong child_index;
        zend_string* string_key;
        zval* child_value;
        ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(children), child_index, string_key, child_value) {
            if (string_key != nullptr || Z_TYPE_P(child_value) != IS_OBJECT) continue;
            zend_object* child = Z_OBJ_P(child_value);
            if (runs && !in_ranges(window_copy, static_cast<zend_long>(child_index)) && deferrable(encoder, child)
                && !has_property(child, encoder.window.section)) {
                join_run(static_cast<zend_long>(child_index));
                continue;
            }
            if (!flush_run()) return false;
            if (!encode_child(child, child_index)) return false;
        } ZEND_HASH_FOREACH_END();
        if (!flush_run()) return false;
    } else {
        // VirtualizedList::of(): rows outside the window are keyed View
        // placeholders (LazyRows::placeholder()), written here without
        // building them; rows inside it are built by LazyRows::row().
        zval* keys = prop(lazy, layout.lazy_keys);
        if (Z_TYPE_P(keys) != IS_ARRAY) return true;
        // Builds one row inside the window (LazyRows::row()).
        auto build_row = [&](zend_ulong row) -> bool {
            zval argument, built;
            ZVAL_LONG(&argument, static_cast<zend_long>(row));
            zend_call_method_with_1_params(lazy, lazy->ce, nullptr, "row", &built, &argument);
            if (EG(exception)) {
                zval_ptr_dtor(&built);
                return false;
            }
            const bool encoded = Z_TYPE(built) != IS_OBJECT || (flush_run() && encode_child(Z_OBJ(built), row));
            zval_ptr_dtor(&built);
            return encoded;
        };
        HashTable* key_table = Z_ARRVAL_P(keys);
        if (runs && HT_IS_PACKED(key_table) && HT_IS_WITHOUT_HOLES(key_table)) {
            // A list of keys (the VirtualizedList::of() case): rows outside the
            // window only grow the current run, so walk the window ranges and
            // build their rows instead of testing every row against the
            // window. Same rows and order as the loop below (#702).
            const zend_long count = static_cast<zend_long>(zend_hash_num_elements(key_table));
            Ranges inside;
            for (const auto& [from, to] : window_copy) {
                const zend_long a = std::max<zend_long>(from, 0);
                const zend_long b = std::min(to, count);
                if (a < b) inside = add_range(std::move(inside), a, b);
            }
            zval* packed = key_table->arPacked;
            auto join_rows = [&](zend_long from, zend_long to) {
                for (zend_long row = from; row < to; ++row) {
                    if (Z_TYPE(packed[row]) == IS_STRING) join_run(row);
                }
            };
            zend_long next = 0;
            for (const auto& [from, to] : inside) {
                join_rows(next, from);
                for (zend_long row = from; row < to; ++row) {
                    if (Z_TYPE(packed[row]) != IS_STRING) continue;
                    if (!build_row(static_cast<zend_ulong>(row))) return false;
                }
                next = to;
            }
            join_rows(next, count);
        } else {
            zend_ulong row;
            zend_string* string_key;
            zval* key;
            ZEND_HASH_FOREACH_KEY_VAL(key_table, row, string_key, key) {
                if (string_key != nullptr || Z_TYPE_P(key) != IS_STRING) continue;
                if (window != nullptr && !in_ranges(window_copy, static_cast<zend_long>(row)) && runs) {
                    join_run(static_cast<zend_long>(row));
                    continue;
                }
                if (sized && !in_ranges(window_copy, static_cast<zend_long>(row))) {
                    // LazyRows::placeholder(): sized like the row last measured.
                    zval argument, placeholder;
                    ZVAL_LONG(&argument, static_cast<zend_long>(row));
                    zend_call_method_with_1_params(lazy, lazy->ce, nullptr, "placeholder", &placeholder, &argument);
                    if (EG(exception)) {
                        zval_ptr_dtor(&placeholder);
                        return false;
                    }
                    const bool encoded = Z_TYPE(placeholder) != IS_OBJECT || encode_child(Z_OBJ(placeholder), row);
                    zval_ptr_dtor(&placeholder);
                    if (!encoded) return false;
                    continue;
                }
                if (window != nullptr && !in_ranges(window_copy, static_cast<zend_long>(row))) {
                    segment.assign("key:", 4);
                    segment.append(Z_STRVAL_P(key), Z_STRLEN_P(key));
                    path.push_back('/');
                    path.append(segment);
                    std::uint64_t child_id = 0;
                    bool encoded = node_id(encoder, path, nullptr, encoder.window.view_kind, child_id);
                    path.resize(mark);
                    if (!encoded) return false;
                    row_indexes[child_id] = static_cast<zend_long>(row);
                    if (++encoder.node_count > kMaxNodes) {
                        throw_logic("Pam Native trees cannot exceed 100,000 nodes.");
                        return false;
                    }
                    NodeRecord placeholder;
                    placeholder.id = child_id;
                    placeholder.parent = id;
                    placeholder.index = static_cast<std::uint32_t>(row);
                    placeholder.kind = static_cast<std::uint8_t>(encoder.window.view_kind);
                    placeholder.values.emplace_back(static_cast<std::uint16_t>(encoder.window.placeholder), std::string("\x04\x01", 2));
                    encoder.items->push_back(Item{std::move(placeholder), nullptr});
                    continue;
                }
                if (!build_row(row)) return false;
            } ZEND_HASH_FOREACH_END();
        }
        if (!flush_run()) return false;
        // Rows built before but outside this window are dropped (their
        // components unmount): LazyRows::settle().
        zval settled;
        zend_call_method_with_0_params(lazy, lazy->ce, nullptr, "settle", &settled);
        zval_ptr_dtor(&settled);
        if (EG(exception)) return false;
    }
    if (window != nullptr) {
        path.resize(mark);
        auto& list = encoder.window_lists[id];
        list.path = path;
        list.sized = sized;
        list.rows = std::move(row_indexes);
    }
    return true;
}

// The subtree cached for this element and path, written again as it is
// (TreeEncoder::encodeNode()): only its root's placement can change.
bool reuse_subtree(Encoder& encoder, Subtree& cached, std::uint64_t id, std::uint64_t parent, std::uint32_t index,
                   const std::string& path) {
    if (encoder.node_count + cached.count > kMaxNodes) {
        throw_logic("Pam Native trees cannot exceed 100,000 nodes.");
        return false;
    }
    const NodeRecord& root = cached.items[0].node;
    if (encoder.emitted == 0 || cached.emitting != encoder.emitted) {
        // Not part of the last frame: its ids join this frame's reserved
        // ids. node_id() reserved the root's; any other overlap is an
        // identity collision.
        bool collided = false;
        auto reserve = [&](const NodeRecord& node) {
            if (!encoder.ids.insert(node.id).second && !(node.id == id && root.id == id)) collided = true;
        };
        reserve(root);
        each_node_below(cached, reserve);
        if (collided) {
            throw_logic("Element identity collision at " + path + "; assign a unique key.");
            return false;
        }
    }
    Item& reference = encoder.items->emplace_back(Item{NodeRecord{}, cached.shared_from_this()});
    if (root.parent != parent || root.index != index) {
        // A reused (memoized or keyed) subtree can sit at a new sibling
        // position under the same path: only its root's placement changes.
        reference.node = root;
        reference.node.parent = parent;
        reference.node.index = index;
        reference.placed = true;
    }
    encoder.node_count += cached.count;
    if (Z_TYPE(cached.callbacks) == IS_ARRAY) {
        zend_string* key;
        zval* callback;
        ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL(cached.callbacks), key, callback) {
            if (key == nullptr) continue;
            if (zend_hash_add(Z_ARRVAL(encoder.callbacks), key, callback) != nullptr) Z_TRY_ADDREF_P(callback);
        } ZEND_HASH_FOREACH_END();
    }
    return true;
}

bool encode_node(Encoder& encoder, zend_object* element, std::uint64_t id, std::uint64_t parent,
                 std::uint32_t index, std::string& path) {
    // Only the root, keyed/DOM and reusable (component) subtrees are cached.
    const bool root = path == "root";
    const bool cacheable = root || nullable_string(element, layout.element_key) != nullptr
        || nullable_string(element, layout.dom_identity) != nullptr
        || Z_TYPE_P(prop(element, layout.reusable)) == IS_TRUE;
    if (!cacheable) return encode_node_body(encoder, element, id, parent, index, path);

    Subtree* cached = cached_subtree(encoder, element, path);
    if (cached != nullptr && cached->window_stamp >= 0) {
        if (cached->window_stamp != static_cast<std::int64_t>(encoder.window_generation)) {
            // Contains a windowed list whose window moved since.
            cached = nullptr;
        } else {
            ++encoder.windowed_lists;
        }
    }
    if (cached != nullptr) return reuse_subtree(encoder, *cached, id, parent, index, path);

    HashTable* callbacks = Z_ARRVAL(encoder.callbacks);
    const std::uint32_t callback_start = callbacks->nNumUsed;
    const std::size_t windowed_before = encoder.windowed_lists;
    const std::size_t count_before = encoder.node_count;
    auto subtree = std::make_shared<Subtree>();
    zval* children = prop(element, layout.children);
    subtree->items.reserve(1 + (Z_TYPE_P(children) == IS_ARRAY ? zend_hash_num_elements(Z_ARRVAL_P(children)) : 0));
    std::vector<Item>* outer = encoder.items;
    encoder.items = &subtree->items;
    const bool encoded = encode_node_body(encoder, element, id, parent, index, path);
    encoder.items = outer;
    if (!encoded) return false;
    if (!root && encoder.node_count - count_before <= 1) {
        // No children: the node joins the enclosing subtree.
        outer->push_back(std::move(subtree->items[0]));
        return true;
    }
    subtree->count = encoder.node_count - count_before;
    if (callbacks->nNumUsed > callback_start && !HT_IS_PACKED(callbacks)) {
        // Callbacks are "id:kind" string keys appended in frame order.
        array_init_size(&subtree->callbacks, callbacks->nNumUsed - callback_start);
        for (std::uint32_t i = callback_start; i < callbacks->nNumUsed; ++i) {
            Bucket* bucket = callbacks->arData + i;
            if (Z_ISUNDEF(bucket->val) || bucket->key == nullptr) continue;
            Z_TRY_ADDREF(bucket->val);
            zend_hash_add_new(Z_ARRVAL(subtree->callbacks), bucket->key, &bucket->val);
        }
    }
    if (encoder.windowed_lists != windowed_before) {
        subtree->window_stamp = static_cast<std::int64_t>(encoder.window_generation);
    }
    GC_ADDREF(element);
    subtree->element = element;
    subtree->path = path;
    encoder.built.push_back(subtree.get());
    outer->push_back(Item{NodeRecord{}, std::move(subtree)});
    return true;
}

void append_node_bytes(std::string& out, const NodeRecord& node) {
    put_u64(out, node.id);
    put_u64(out, node.parent);
    put_u32(out, node.index);
    out.push_back(static_cast<char>(node.kind));
    put_u16(out, static_cast<std::uint32_t>(node.values.size()));
    for (const auto& [key, value] : node.values) {
        put_u16(out, key);
        out.append(value.view());
    }
}

// TreeEncoder::collision(): the first id the frame holds twice.
void collision(Encoder& encoder, const Item& tree) {
    std::unordered_set<std::uint64_t> seen;
    bool found = false;
    std::uint64_t duplicate = 0;
    each_node(tree, [&](const NodeRecord& node) {
        if (!found && !seen.insert(node.id).second) {
            found = true;
            duplicate = node.id;
        }
    });
    std::string identity("root|0");
    if (found) {
        auto owner = encoder.id_identities.find(duplicate);
        if (owner != encoder.id_identities.end()) identity = owner->second;
    }
    const std::size_t bar = identity.rfind('|');
    throw_logic("Element identity collision at " + identity.substr(0, bar == std::string::npos ? 0 : bar)
                + "; assign a unique key.");
}

// Marks a subtree and the subtrees inside it as emitted by this attempt.
void retain(Encoder& encoder, Subtree& subtree) {
    subtree.emitting = encoder.attempts;
    for (const Item& item : subtree.items) {
        if (item.sub) retain(encoder, *item.sub);
    }
}

// A complete frame (TreeEncoder::flatten() + fullFrame()); $nodes gets the
// frame's nodes by id.
bool build_full_frame(Encoder& encoder, const Item& tree, std::uint64_t root_id, std::string& frame,
                      std::unordered_map<std::uint64_t, const NodeRecord*>& nodes) {
    retain(encoder, *tree.sub);
    std::vector<const NodeRecord*> order;
    order.reserve(encoder.node_count);
    nodes.reserve(encoder.node_count);
    std::size_t estimate = 18;
    each_node(tree, [&](const NodeRecord& node) {
        order.push_back(&node);
        nodes.emplace(node.id, &node);
        estimate += 23;
        for (const auto& value : node.values) estimate += 2 + value.second.size();
    });
    if (nodes.size() != encoder.node_count) {
        collision(encoder, tree);
        return false;
    }
    frame.reserve(estimate);
    frame.append("PNT1", 4);
    put_u16(frame, 1);
    put_u64(frame, root_id);
    put_u32(frame, static_cast<std::uint32_t>(encoder.node_count));
    for (const NodeRecord* node : order) append_node_bytes(frame, *node);
    return true;
}

void sorted_by_key(const std::vector<WireProperty>& values, std::vector<const WireProperty*>& out) {
    out.clear();
    out.reserve(values.size());
    for (const auto& value : values) out.push_back(&value);
    std::stable_sort(out.begin(), out.end(), [](const auto* a, const auto* b) { return a->first < b->first; });
}

// PatchBuilder: creates, moves and property updates in frame order, and the
// nodes that differ from the committed ones.
struct Patch {
    std::uint32_t count = 0;
    std::size_t created = 0;
    std::string creates, moves, updates;
    std::vector<std::pair<std::uint64_t, const NodeRecord*>> changed;
};

void diff_node(Encoder& encoder, const NodeRecord& node, Patch& patch) {
    auto at = encoder.committed.find(node.id);
    if (at != encoder.committed.end() && at->second == &node) return;
    patch.changed.emplace_back(node.id, &node);
    std::uint32_t& count = patch.count;
    std::string& updates = patch.updates;
    if (at == encoder.committed.end()) {
        patch.creates.push_back('\x01');
        append_node_bytes(patch.creates, node);
        ++count;
        ++patch.created;
        return;
    }
    const NodeRecord& previous = *at->second;
    if (previous.parent != node.parent || previous.index != node.index || previous.kind != node.kind) {
        patch.moves.push_back('\x04');
        put_u64(patch.moves, node.id);
        put_u64(patch.moves, node.parent);
        put_u32(patch.moves, node.index);
        ++count;
    }
    if (previous.values == node.values) return;
    std::size_t i = 0, j = 0;
    // Sorted views of both sides: the values themselves are not copied.
    static thread_local std::vector<const WireProperty*> before, after;
    sorted_by_key(previous.values, before);
    sorted_by_key(node.values, after);
    while (i < before.size() || j < after.size()) {
        const bool take_before = j >= after.size() || (i < before.size() && before[i]->first < after[j]->first);
        const bool take_after = i >= before.size() || (j < after.size() && after[j]->first < before[i]->first);
        if (take_before) {
            updates.push_back('\x03');
            put_u64(updates, node.id);
            put_u16(updates, before[i]->first);
            updates.push_back('\x02');
            ++count;
            ++i;
        } else if (take_after) {
            updates.push_back('\x03');
            put_u64(updates, node.id);
            put_u16(updates, after[j]->first);
            updates.push_back('\x01');
            updates.append(after[j]->second.view());
            ++count;
            ++j;
        } else {
            if (!(before[i]->second == after[j]->second)) {
                updates.push_back('\x03');
                put_u64(updates, node.id);
                put_u16(updates, after[j]->first);
                updates.push_back('\x01');
                updates.append(after[j]->second.view());
                ++count;
            }
            ++i;
            ++j;
        }
    }
}

// TreeEncoder::walk(): diffs one subtree in frame order. A subtree the last
// frame emitted is unchanged: only its root can differ.
void walk(Encoder& encoder, const Item& reference, Patch& patch) {
    Subtree& subtree = *reference.sub;
    diff_node(encoder, root_of(reference), patch);
    if (encoder.emitted != 0 && subtree.emitting == encoder.emitted) {
        retain(encoder, subtree);
        return;
    }
    subtree.emitting = encoder.attempts;
    const auto& items = subtree.items;
    for (std::size_t i = 1; i < items.size(); ++i) {
        if (items[i].sub) {
            walk(encoder, items[i], patch);
        } else {
            diff_node(encoder, items[i].node, patch);
        }
    }
}

// TreeEncoder::removed(): ids of the last frame this one no longer has, in
// the last frame's order. Subtrees this frame emits keep all their ids. The
// ids this frame reserved are the ones walk() visited (TreeEncoder's
// $walked): nodes inside subtrees the last frame emitted are not reserved.
void removed(Encoder& encoder, const Item& reference, std::vector<std::uint64_t>& removals) {
    const Subtree& subtree = *reference.sub;
    if (subtree.emitting == encoder.attempts) return;
    const std::uint64_t root = root_of(reference).id;
    if (!encoder.ids.count(root)) removals.push_back(root);
    const auto& items = subtree.items;
    for (std::size_t i = 1; i < items.size(); ++i) {
        if (items[i].sub) {
            removed(encoder, items[i], removals);
        } else if (!encoder.ids.count(items[i].node.id)) {
            removals.push_back(items[i].node.id);
        }
    }
}

// TreeEncoder::patchFrame(): removals (last frame's order), then creates,
// moves and property updates in this frame's order. $frame stays empty
// when nothing changed.
bool build_patch(Encoder& encoder, const Item& tree, std::uint64_t root_id, std::string& frame, Patch& patch,
                 std::vector<std::uint64_t>& removals) {
    walk(encoder, tree, patch);
    removed(encoder, *encoder.tree, removals);
    if (encoder.committed.size() - removals.size() + patch.created != encoder.node_count) {
        collision(encoder, tree);
        return false;
    }
    std::uint32_t count = patch.count + static_cast<std::uint32_t>(removals.size());
    std::string set_root;
    if (encoder.previous_root != root_id) {
        set_root.push_back('\x05');
        put_u64(set_root, root_id);
        ++count;
    }
    if (count == 0) return true;
    frame.reserve(10 + removals.size() * 9 + patch.creates.size() + patch.moves.size() + patch.updates.size()
                  + set_root.size());
    frame.append("PNP1", 4);
    put_u16(frame, 1);
    put_u32(frame, count);
    for (std::uint64_t id : removals) {
        frame.push_back('\x02');
        put_u64(frame, id);
    }
    frame += patch.creates;
    frame += patch.moves;
    frame += patch.updates;
    frame += set_root;
    return true;
}

// TreeEncoder::forget(): a removed node leaves the identity maps, so long
// sessions that mount and unmount many rows keep them at the size of the
// live tree. Ids derive from identities: a node that comes back gets the
// same id.
void forget(Encoder& encoder, std::uint64_t id) {
    auto owner = encoder.id_identities.find(id);
    if (owner == encoder.id_identities.end()) return;
    auto known = encoder.identity_ids.find(std::string_view(owner->second));
    if (known != encoder.identity_ids.end() && known->second.id == id) encoder.identity_ids.erase(known);
    encoder.id_identities.erase(owner);
}

Encoder* find_encoder(zend_long handle) {
    auto at = encoders.find(handle);
    if (at == encoders.end()) {
        throw_logic("Unknown native tree encoder.");
        return nullptr;
    }
    return at->second.get();
}

void release(Encoder& encoder) {
    zval_ptr_dtor(&encoder.event_properties);
    zval_ptr_dtor(&encoder.refresh_hosted);
    zval_ptr_dtor(&encoder.encode_property);
    zval_ptr_dtor(&encoder.event_property);
    zval_ptr_dtor(&encoder.require_extension);
    zval_ptr_dtor(&encoder.last_root);
    zval_ptr_dtor(&encoder.last_callbacks);
    zval_ptr_dtor(&encoder.callbacks);
    ZVAL_UNDEF(&encoder.last_root);
    ZVAL_UNDEF(&encoder.last_callbacks);
    ZVAL_UNDEF(&encoder.callbacks);
    encoder.committed.clear();
    forget_subtrees(encoder);
    encoder.tree.reset();
    prune_shared(encoder, true);
}

PHP_FUNCTION(pam_native_encoder_create) {
    zval* event_properties;
    zval* refresh_kinds;
    zval* refresh_hosted;
    zval* encode_property;
    zval* event_property;
    zval* window = nullptr;
    zval* text_scale_keys = nullptr;
    zval* require_extension = nullptr;
    ZEND_PARSE_PARAMETERS_START(5, 8)
        Z_PARAM_ARRAY(event_properties)
        Z_PARAM_ARRAY(refresh_kinds)
        Z_PARAM_OBJECT(refresh_hosted)
        Z_PARAM_OBJECT(encode_property)
        Z_PARAM_OBJECT(event_property)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY(window)
        Z_PARAM_ARRAY(text_scale_keys)
        Z_PARAM_OBJECT(require_extension)
    ZEND_PARSE_PARAMETERS_END();
    if (!resolve_layout()) {
        throw_logic("The native tree encoder cannot resolve the Element layout.");
        RETURN_THROWS();
    }
    auto encoder = std::make_unique<Encoder>();
    ZVAL_COPY(&encoder->event_properties, event_properties);
    ZVAL_COPY(&encoder->refresh_hosted, refresh_hosted);
    ZVAL_COPY(&encoder->encode_property, encode_property);
    ZVAL_COPY(&encoder->event_property, event_property);
    if (require_extension != nullptr) {
        ZVAL_COPY(&encoder->require_extension, require_extension);
    } else {
        ZVAL_UNDEF(&encoder->require_extension);
    }
    ZVAL_UNDEF(&encoder->last_root);
    ZVAL_UNDEF(&encoder->last_callbacks);
    ZVAL_UNDEF(&encoder->callbacks);
    zval* kind;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(refresh_kinds), kind) {
        if (Z_TYPE_P(kind) == IS_LONG) encoder->refresh_kinds.insert(Z_LVAL_P(kind));
    } ZEND_HASH_FOREACH_END();
    if (window != nullptr) {
        // [virtualList kind, ListPlaceholder, ListWindowed, ListHorizontal,
        //  ListInitialScrollIndex, StickyHeader, ListFullSpan, min rows,
        //  initial rows, margin rows, View kind, ListNumColumns,
        //  ListPlaceholderRows, ListSection]
        zend_long values[14];
        std::size_t count = 0;
        zval* value;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(window), value) {
            if (count < 14) values[count++] = Z_TYPE_P(value) == IS_LONG ? Z_LVAL_P(value) : -1;
        } ZEND_HASH_FOREACH_END();
        if (count == 14) {
            auto& w = encoder->window;
            w.virtual_list = values[0];
            w.placeholder = values[1];
            w.windowed = values[2];
            w.horizontal = values[3];
            w.initial_index = values[4];
            w.sticky = values[5];
            w.full_span = values[6];
            w.min_rows = static_cast<std::size_t>(values[7]);
            w.initial_rows = static_cast<std::size_t>(values[8]);
            w.margin_rows = static_cast<std::size_t>(values[9]);
            w.view_kind = values[10];
            w.num_columns = values[11];
            w.placeholder_rows = values[12];
            w.section = values[13];
        }
    }
    if (text_scale_keys != nullptr) {
        // [Text kind, Input kind, FontSize, TextMaxFontSizeMultiplier,
        //  TextAllowFontScaling]
        zend_long values[5];
        std::size_t count = 0;
        zval* value;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(text_scale_keys), value) {
            if (count < 5) values[count++] = Z_TYPE_P(value) == IS_LONG ? Z_LVAL_P(value) : -1;
        } ZEND_HASH_FOREACH_END();
        if (count == 5) {
            auto& t = encoder->text_scale;
            t.text_kind = values[0];
            t.input_kind = values[1];
            t.font_size = values[2];
            t.max_font_scale = values[3];
            t.allow_font_scaling = values[4];
        }
    }
    const zend_long handle = next_handle++;
    encoders.emplace(handle, std::move(encoder));
    RETURN_LONG(handle);
}

PHP_FUNCTION(pam_native_encoder_destroy) {
    zend_long handle;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(handle)
    ZEND_PARSE_PARAMETERS_END();
    auto at = encoders.find(handle);
    if (at != encoders.end()) {
        release(*at->second);
        encoders.erase(at);
    }
}

PHP_FUNCTION(pam_native_encoder_reset) {
    zend_long handle;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(handle)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    encoder->has_previous = false;
    encoder->emitted = 0;
    zval_ptr_dtor(&encoder->last_root);
    ZVAL_UNDEF(&encoder->last_root);
}

PHP_FUNCTION(pam_native_encoder_encode) {
    zend_long handle;
    zval* root_value;
    zval* text_scale = nullptr;
    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_LONG(handle)
        Z_PARAM_OBJECT_OF_CLASS(root_value, layout.element ? layout.element : zend_standard_class_def)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_OR_NULL(text_scale)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    // [maximum, display, displayFontSize] while a TextScalePolicy is active.
    encoder->text_scale.active = false;
    if (text_scale != nullptr && zend_hash_num_elements(Z_ARRVAL_P(text_scale)) == 3) {
        zval* maximum = zend_hash_index_find(Z_ARRVAL_P(text_scale), 0);
        zval* display = zend_hash_index_find(Z_ARRVAL_P(text_scale), 1);
        zval* display_font_size = zend_hash_index_find(Z_ARRVAL_P(text_scale), 2);
        if (maximum != nullptr && display != nullptr && display_font_size != nullptr) {
            encoder->text_scale.active = true;
            encoder->text_scale.maximum = zval_get_double(maximum);
            encoder->text_scale.display = zval_get_double(display);
            encoder->text_scale.display_font_size = zval_get_double(display_font_size);
        }
    }

    zval holder;
    ZVAL_UNDEF(&holder);
    zend_object* root = refresh_hosted(*encoder, Z_OBJ_P(root_value), &holder);
    if (root == nullptr) {
        zval_ptr_dtor(&holder);
        RETURN_THROWS();
    }
    // Values capped by a TextScalePolicy follow it: a changed policy does
    // not reuse what was encoded under the previous one.
    const auto& scale = encoder->text_scale;
    const bool scale_changed = scale.active != encoder->cached_scale_active
        || (scale.active
            && (scale.maximum != encoder->cached_scale[0] || scale.display != encoder->cached_scale[1]
                || scale.display_font_size != encoder->cached_scale[2]));
    if (scale_changed) {
        forget_subtrees(*encoder);
        encoder->cached_scale_active = scale.active;
        encoder->cached_scale[0] = scale.maximum;
        encoder->cached_scale[1] = scale.display;
        encoder->cached_scale[2] = scale.display_font_size;
    }
    // The committed tree is this very root: nothing to encode.
    if (!scale_changed && encoder->has_previous && Z_TYPE(encoder->last_root) == IS_OBJECT
        && Z_OBJ(encoder->last_root) == root && encoder->encoded_generation == encoder->window_generation) {
        zval_ptr_dtor(&holder);
        array_init(return_value);
        add_assoc_null(return_value, "frame");
        Z_TRY_ADDREF(encoder->last_callbacks);
        add_assoc_zval(return_value, "callbacks", &encoder->last_callbacks);
        add_assoc_bool(return_value, "full", false);
        return;
    }

    ++encoder->shared_generation;
    ++encoder->attempts;
    encoder->ids.clear();
    encoder->built.clear();
    encoder->node_count = 0;
    encoder->windowed_lists = 0;
    zval_ptr_dtor(&encoder->callbacks);
    array_init(&encoder->callbacks);

    std::uint64_t root_id = 0;
    std::string path("root");
    path.reserve(256);
    std::vector<Item> top;
    encoder->items = &top;
    const bool encoded = node_id(*encoder, path, nullable_string(root, layout.dom_identity), element_kind(root), root_id)
        && encode_node(*encoder, root, root_id, 0, 0, path);
    encoder->items = nullptr;
    if (!encoded || EG(exception) || top.size() != 1 || !top[0].sub) {
        encoder->built.clear();
        zval_ptr_dtor(&holder);
        RETURN_THROWS();
    }
    auto tree = std::make_shared<Item>(std::move(top[0]));

    const bool full = !encoder->has_previous;
    std::string frame;
    std::unordered_map<std::uint64_t, const NodeRecord*> nodes;
    Patch patch;
    std::vector<std::uint64_t> removals;
    const bool built = full ? build_full_frame(*encoder, *tree, root_id, frame, nodes)
                            : build_patch(*encoder, *tree, root_id, frame, patch, removals);
    if (!built) {
        encoder->built.clear();
        zval_ptr_dtor(&holder);
        RETURN_THROWS();
    }
    const bool has_frame = !frame.empty();

    if (full) {
        // Identities of nodes the frame no longer has are forgotten.
        if (encoder->id_identities.size() > nodes.size()) {
            std::vector<std::uint64_t> stale;
            for (const auto& [id, identity] : encoder->id_identities) {
                if (!nodes.count(id)) stale.push_back(id);
            }
            for (std::uint64_t id : stale) forget(*encoder, id);
        }
        encoder->committed.swap(nodes);
    } else {
        for (std::uint64_t id : removals) {
            encoder->committed.erase(id);
            forget(*encoder, id);
        }
        for (const auto& [id, node] : patch.changed) encoder->committed[id] = node;
    }
    // The last frame's subtrees that this one does not hold are released
    // here, and leave the cache.
    encoder->tree = std::move(tree);
    encoder->emitted = encoder->attempts;
    for (Subtree* subtree : encoder->built) remember(*encoder, *subtree);
    encoder->built.clear();
    prune_shared(*encoder);
    encoder->previous_root = root_id;
    encoder->has_previous = true;
    encoder->encoded_generation = encoder->window_generation;
    // Windows of lists that are no longer in the tree are forgotten.
    for (auto it = encoder->window_lists.begin(); it != encoder->window_lists.end();) {
        if (encoder->committed.count(it->first)) {
            ++it;
            continue;
        }
        encoder->window_ranges.erase(it->second.path);
        it = encoder->window_lists.erase(it);
    }
    zval_ptr_dtor(&encoder->last_root);
    ZVAL_OBJ_COPY(&encoder->last_root, root);
    zval_ptr_dtor(&encoder->last_callbacks);
    ZVAL_COPY(&encoder->last_callbacks, &encoder->callbacks);
    zval_ptr_dtor(&holder);

    array_init(return_value);
    if (has_frame) {
        add_assoc_stringl(return_value, "frame", frame.data(), frame.size());
    } else {
        add_assoc_null(return_value, "frame");
    }
    Z_TRY_ADDREF(encoder->callbacks);
    add_assoc_zval(return_value, "callbacks", &encoder->callbacks);
    add_assoc_bool(return_value, "full", full);
}

// TreeEncoder::extendWindow().
// TreeEncoder::extendWindowRows(): grows the window around rows first..last.
bool extend_rows(Encoder* encoder, const std::string& path, zend_long first, zend_long last) {
    if (first < 0 || last < 0) return false;
    if (last < first) std::swap(first, last);
    const zend_long margin = std::max<zend_long>(static_cast<zend_long>(encoder->window.margin_rows), (last - first + 1) * 2);
    Ranges& ranges = encoder->window_ranges[path];
    if (covers(ranges, std::max<zend_long>(0, first - margin / 2), last + margin / 2 + 1)) return false;
    // Sliding window (TreeEncoder::WINDOW_KEEP_MARGINS): rows farther than
    // four margins from the visible ones go back to placeholders.
    const zend_long keep = margin * 4;
    // The head stays materialized (a filtered or reset list shows it at once).
    ranges = add_range(
        clip_ranges(add_range(ranges, std::max<zend_long>(0, first - margin), last + margin + 1), first - keep, last + keep + 1),
        0,
        static_cast<zend_long>(encoder->window.initial_rows));
    ++encoder->window_generation;
    return true;
}

PHP_FUNCTION(pam_native_encoder_extend_window) {
    zend_long handle, list_id, first_id, last_id;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_LONG(handle)
        Z_PARAM_LONG(list_id)
        Z_PARAM_LONG(first_id)
        Z_PARAM_LONG(last_id)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    auto list = encoder->window_lists.find(static_cast<std::uint64_t>(list_id));
    // `windowSize` lists move through ListWindow::extend() (row indexes).
    if (list == encoder->window_lists.end() || list->second.sized) RETURN_FALSE;
    const auto& rows = list->second.rows;
    auto first_at = rows.find(static_cast<std::uint64_t>(first_id));
    if (first_at == rows.end()) RETURN_FALSE;
    zend_long first = first_at->second;
    auto last_at = rows.find(static_cast<std::uint64_t>(last_id));
    zend_long last = last_at == rows.end() ? first : last_at->second;
    RETURN_BOOL(extend_rows(encoder, list->second.path, first, last));
}

PHP_FUNCTION(pam_native_encoder_extend_window_rows) {
    zend_long handle, list_id, first, last;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_LONG(handle)
        Z_PARAM_LONG(list_id)
        Z_PARAM_LONG(first)
        Z_PARAM_LONG(last)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    auto list = encoder->window_lists.find(static_cast<std::uint64_t>(list_id));
    if (list == encoder->window_lists.end() || list->second.sized) RETURN_FALSE;
    RETURN_BOOL(extend_rows(encoder, list->second.path, first, last));
}

// Whether list node list_id was last encoded as a `windowSize` list.
PHP_FUNCTION(pam_native_encoder_window_sized) {
    zend_long handle, list_id;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(handle)
        Z_PARAM_LONG(list_id)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    auto list = encoder->window_lists.find(static_cast<std::uint64_t>(list_id));
    RETURN_BOOL(list != encoder->window_lists.end() && list->second.sized);
}

// A `windowSize` list's ListWindow moved: the next encode re-walks it.
PHP_FUNCTION(pam_native_encoder_invalidate) {
    zend_long handle;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(handle)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    ++encoder->window_generation;
}

PHP_FUNCTION(pam_native_encoder_nodes) {
    zend_long handle;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(handle)
    ZEND_PARSE_PARAMETERS_END();
    Encoder* encoder = find_encoder(handle);
    if (encoder == nullptr) RETURN_THROWS();
    array_init_size(return_value, static_cast<uint32_t>(encoder->committed.size()));
    if (!encoder->tree) return;
    each_node(*encoder->tree, [&](const NodeRecord& node) {
        zval entry, values;
        array_init_size(&entry, 5);
        add_next_index_long(&entry, static_cast<zend_long>(node.id));
        add_next_index_long(&entry, static_cast<zend_long>(node.parent));
        add_next_index_long(&entry, static_cast<zend_long>(node.index));
        add_next_index_long(&entry, node.kind);
        array_init_size(&values, static_cast<uint32_t>(node.values.size()));
        for (const auto& [key, value] : node.values) {
            const std::string_view bytes = value.view();
            add_index_stringl(&values, key, bytes.data(), bytes.size());
        }
        add_next_index_zval(&entry, &values);
        add_next_index_zval(return_value, &entry);
    });
}

// Style::properties(): the non-null fields as wire properties, in KEYS
// order (enums as their backing values, GridTemplate via toWire()).
struct StyleLayout {
    zend_class_entry* style = nullptr;
    zend_class_entry* grid_template = nullptr;
    std::vector<std::pair<std::uint32_t, zend_long>> fields;  // property offset, wire key
    bool ready = false;
};
StyleLayout style_layout;

bool resolve_style_layout(zend_object* style, zval* keys) {
    if (style_layout.ready && style_layout.style == style->ce) return true;
    style_layout = StyleLayout{};
    style_layout.style = style->ce;
    zend_string* grid = zend_string_init("Pam\\Native\\GridTemplate", sizeof("Pam\\Native\\GridTemplate") - 1, 0);
    style_layout.grid_template = zend_lookup_class(grid);
    zend_string_release(grid);
    zend_string* field;
    zval* key;
    ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(keys), field, key) {
        if (field == nullptr || Z_TYPE_P(key) != IS_LONG) return false;
        auto* info = static_cast<zend_property_info*>(zend_hash_find_ptr(&style->ce->properties_info, field));
        if (info == nullptr || (info->flags & ZEND_ACC_STATIC)) return false;
        style_layout.fields.emplace_back(info->offset, Z_LVAL_P(key));
    } ZEND_HASH_FOREACH_END();
    style_layout.ready = true;
    return true;
}

PHP_FUNCTION(pam_native_style_properties) {
    zval* style_value;
    zval* keys;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT(style_value)
        Z_PARAM_ARRAY(keys)
    ZEND_PARSE_PARAMETERS_END();
    zend_object* style = Z_OBJ_P(style_value);
    if (!resolve_style_layout(style, keys)) {
        throw_logic("The native style reader cannot resolve the Style layout.");
        RETURN_THROWS();
    }
    array_init(return_value);
    for (const auto& [offset, key] : style_layout.fields) {
        zval* value = OBJ_PROP(style, offset);
        ZVAL_DEREF(value);
        if (Z_TYPE_P(value) == IS_NULL || Z_TYPE_P(value) == IS_UNDEF) continue;
        if (Z_TYPE_P(value) == IS_OBJECT) {
            zend_object* object = Z_OBJ_P(value);
            if (object->ce->ce_flags & ZEND_ACC_ENUM) {
                zval* backing = zend_enum_fetch_case_value(object);
                Z_TRY_ADDREF_P(backing);
                zend_hash_index_update(Z_ARRVAL_P(return_value), static_cast<zend_ulong>(key), backing);
                continue;
            }
            if (style_layout.grid_template != nullptr && object->ce == style_layout.grid_template) {
                zval wire;
                zend_call_method_with_0_params(object, object->ce, nullptr, "towire", &wire);
                if (EG(exception)) {
                    zval_ptr_dtor(&wire);
                    RETURN_THROWS();
                }
                zend_hash_index_update(Z_ARRVAL_P(return_value), static_cast<zend_ulong>(key), &wire);
                continue;
            }
        }
        Z_TRY_ADDREF_P(value);
        zend_hash_index_update(Z_ARRVAL_P(return_value), static_cast<zend_ulong>(key), value);
    }
}

}  // namespace pam_tree_encoder_detail

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_style_properties, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, style, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, keys, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_extend_window_rows, 0, 4, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, list, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, first, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, last, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_extend_window, 0, 4, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, listId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, firstRowId, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, lastRowId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_create, 0, 5, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, eventProperties, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, refreshKinds, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, refreshHosted, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, encodeProperty, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, eventProperty, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, window, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, textScaleKeys, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, requireExtension, IS_OBJECT, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_window_sized, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, listId, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_handle, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_encode, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, root, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, textScale, IS_ARRAY, 1)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_encoder_nodes, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, handle, IS_LONG, 0)
ZEND_END_ARG_INFO()

const zend_function_entry pam_tree_encoder_functions[] = {
    ZEND_RAW_FENTRY("pam_native_encoder_create", pam_tree_encoder_detail::zif_pam_native_encoder_create, arginfo_pam_native_encoder_create, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_destroy", pam_tree_encoder_detail::zif_pam_native_encoder_destroy, arginfo_pam_native_encoder_handle, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_reset", pam_tree_encoder_detail::zif_pam_native_encoder_reset, arginfo_pam_native_encoder_handle, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_encode", pam_tree_encoder_detail::zif_pam_native_encoder_encode, arginfo_pam_native_encoder_encode, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_extend_window", pam_tree_encoder_detail::zif_pam_native_encoder_extend_window, arginfo_pam_native_encoder_extend_window, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_window_sized", pam_tree_encoder_detail::zif_pam_native_encoder_window_sized, arginfo_pam_native_encoder_window_sized, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_invalidate", pam_tree_encoder_detail::zif_pam_native_encoder_invalidate, arginfo_pam_native_encoder_handle, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_extend_window_rows", pam_tree_encoder_detail::zif_pam_native_encoder_extend_window_rows, arginfo_pam_native_encoder_extend_window_rows, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_style_properties", pam_tree_encoder_detail::zif_pam_native_style_properties, arginfo_pam_native_style_properties, 0, nullptr, nullptr)
    ZEND_RAW_FENTRY("pam_native_encoder_nodes", pam_tree_encoder_detail::zif_pam_native_encoder_nodes, arginfo_pam_native_encoder_nodes, 0, nullptr, nullptr)
    ZEND_FE_END
};

void pam_tree_encoder_shutdown() {
    using namespace pam_tree_encoder_detail;
    for (auto& [handle, encoder] : encoders) release(*encoder);
    encoders.clear();
    layout = ElementLayout{};
    style_layout = StyleLayout{};
}
