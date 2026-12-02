// Desktop wire fixtures: tools/protocol_fixture_generator.rs on pam-desktop-wire
// (desktop table 2001..=2052, node kind 32), plus `U` lines for
// Layout::layout_units. Built as an example of the Rust crate, output saved to
// tests/fixtures/desktop_wire_v1.tsv.
use pam_desktop_wire::*;
use std::fmt::Write;

struct Rng(u64);
impl Rng {
    fn next(&mut self) -> u64 { self.0 ^= self.0 << 13; self.0 ^= self.0 >> 7; self.0 ^= self.0 << 17; self.0 }
    fn below(&mut self, n: u64) -> u64 { self.next() % n }
    fn chance(&mut self, percent: u64) -> bool { self.below(100) < percent }
}

fn hex(b: &[u8]) -> String { b.iter().map(|x| format!("{x:02x}")).collect() }

fn value_dump(v: &PropValue) -> String {
    match v {
        PropValue::String(s) => format!("s{}", hex(s.as_bytes())),
        PropValue::Integer(i) => format!("i{i}"),
        PropValue::Float(f) => format!("f{:016x}", f.to_bits()),
        PropValue::Boolean(b) => format!("b{}", u8::from(*b)),
        PropValue::Bytes(b) => format!("y{}", hex(b)),
    }
}
fn node_dump(n: &Node) -> String {
    let mut s = format!("{},{},{},{}:", n.id, n.parent, n.index, n.kind as u8);
    let parts: Vec<String> = n.properties.iter().map(|(k, v)| format!("{}={}", *k as u16, value_dump(v))).collect();
    s.push_str(&parts.join(","));
    s
}
fn tree_dump(t: &Tree) -> String {
    let mut s = format!("root={}", t.root);
    for n in t.nodes.values() { write!(s, "|{}", node_dump(n)).unwrap(); }
    s
}
fn patch_dump(p: &Patch) -> String {
    p.operations.iter().map(|o| match o {
        PatchOperation::Create(n) => format!("C{}", node_dump(n)),
        PatchOperation::Remove { id } => format!("R{id}"),
        PatchOperation::Update(u) => format!("U{},{}={}", u.id, u.key as u16, u.value.as_ref().map_or("-".to_owned(), value_dump)),
        PatchOperation::Move { id, parent, index } => format!("M{id},{parent},{index}"),
        PatchOperation::SetRoot { id } => format!("S{id}"),
    }).collect::<Vec<_>>().join("|")
}
fn batch_dump(b: &[Mutation]) -> String {
    b.iter().map(|m| match m {
        Mutation::Create(n) => format!("C{}", node_dump(n)),
        Mutation::Remove { id } => format!("R{id}"),
        Mutation::Update { id, key, value } => format!("U{},{}={}", id, *key as u16, value.as_ref().map_or("-".to_owned(), value_dump)),
        Mutation::Move { id, parent, index } => format!("M{id},{parent},{index}"),
        Mutation::Layout { id, frame } => format!("L{id},{:08x},{:08x},{:08x},{:08x}", frame.x.to_bits(), frame.y.to_bits(), frame.width.to_bits(), frame.height.to_bits()),
        Mutation::SetRoot { id } => format!("S{id}"),
    }).collect::<Vec<_>>().join("|")
}

struct W(Vec<u8>);
impl W {
    fn u8(&mut self, v: u8) { self.0.push(v) }
    fn u16(&mut self, v: u16) { self.0.extend(v.to_le_bytes()) }
    fn u32(&mut self, v: u32) { self.0.extend(v.to_le_bytes()) }
    fn u64(&mut self, v: u64) { self.0.extend(v.to_le_bytes()) }
}

const STRINGS: [&str; 8] = ["", "Pam", "Olá, mundo", "日本語テキスト", "emoji 😀 x", "a\u{0}b", "ß straße İ", "line\nbreak"];

fn raw_value(r: &mut Rng, w: &mut W) {
    let mutate = r.chance(3);
    match r.below(5) {
        0 => {
            w.u8(1);
            let mut s = STRINGS[r.below(STRINGS.len() as u64) as usize].as_bytes().to_vec();
            if mutate && !s.is_empty() { let i = r.below(s.len() as u64) as usize; s[i] = [0xff, 0xc0, 0xed, 0x80][r.below(4) as usize]; }
            w.u32(s.len() as u32); w.0.extend(s);
        }
        1 => { w.u8(2); w.u64([0, 1, u64::MAX, i64::MIN as u64, 360, (-200i64) as u64, r.next()][r.below(7) as usize]); }
        2 => {
            w.u8(3);
            let f: f64 = if mutate { [f64::NAN, f64::INFINITY, f64::NEG_INFINITY][r.below(3) as usize] } else { [0.0, -0.0, 1.5, 0.1, 1e-310, -12.75, 1e300, 0.333333][r.below(8) as usize] };
            w.u64(f.to_bits());
        }
        3 => { w.u8(4); w.u8(if mutate { 2 } else { r.below(2) as u8 }); }
        _ => {
            if mutate { w.u8([0, 6, 255][r.below(3) as usize]); return; }
            w.u8(5); let n = r.below(6) as usize; w.u32(n as u32); for _ in 0..n { w.u8(r.next() as u8); }
        }
    }
}
fn raw_key(r: &mut Rng) -> u16 {
    if r.chance(2) { return [0, 544, 1000, 1012, 1041, 2000, 2053, 65535][r.below(8) as usize]; }
    if r.chance(10) { return 1001 + r.below(11) as u16; }
    if r.chance(15) { return 2001 + r.below(52) as u16; }
    1 + r.below(543) as u16
}
fn raw_node(r: &mut Rng, w: &mut W, id: u64, parent: u64, index: u32) {
    w.u64(id); w.u64(parent); w.u32(index);
    w.u8(if r.chance(2) { [0, 33, 200][r.below(3) as usize] } else { 1 + r.below(32) as u8 });
    let count = if r.chance(1) { 129 } else { r.below(6) as u16 };
    w.u16(count);
    let mut keys = Vec::new();
    for _ in 0..count.min(8) {
        let k = if !keys.is_empty() && r.chance(3) { keys[0] } else { raw_key(r) };
        keys.push(k);
        w.u16(k); raw_value(r, w);
    }
}
fn ids(r: &mut Rng, n: usize) -> Vec<u64> {
    let mut v = Vec::new();
    while v.len() < n {
        let id = match r.below(4) { 0 => 1 + r.below(20), 1 => r.next() >> r.below(64), 2 => u64::MAX - r.below(3), _ => 100 + r.below(1000) };
        if id != 0 && !v.contains(&id) { v.push(id); }
    }
    v
}
fn raw_tree(r: &mut Rng) -> Vec<u8> {
    let mut w = W(Vec::new());
    w.0.extend(if r.chance(2) { *b"PNX1" } else { TREE_MAGIC });
    w.u16(if r.chance(2) { 2 } else { 1 });
    let n = 1 + r.below(10) as usize;
    let ids = ids(r, n);
    let root = if r.chance(3) { 999_999_999 } else { ids[0] };
    w.u64(root);
    let declared = if r.chance(3) { [0u32, n as u32 + 1, 100_001][r.below(3) as usize] } else { n as u32 };
    w.u32(declared);
    let mut order: Vec<usize> = (0..n).collect();
    for i in (1..n).rev() { let j = r.below(i as u64 + 1) as usize; order.swap(i, j); }
    let mut sibling = vec![0u32; n];
    for &i in &order {
        let parent_index = if i == 0 { None } else { Some(r.below(i as u64) as usize) };
        let mut parent = parent_index.map_or(0, |p| ids[p]);
        if r.chance(3) { parent = [0, 7_777_777, ids[i], ids[n - 1]][r.below(4) as usize]; }
        let index = match parent_index { Some(p) => { let x = sibling[p]; if !r.chance(4) { sibling[p] += 1; } x } None => 0 };
        let id = if r.chance(2) { [0, ids[0]][r.below(2) as usize] } else { ids[i] };
        raw_node(r, &mut w, id, parent, index);
    }
    if r.chance(3) { w.u8(0); }
    let mut bytes = w.0;
    if r.chance(4) { let cut = r.below(bytes.len() as u64) as usize; bytes.truncate(cut); }
    bytes
}
fn raw_patch(r: &mut Rng) -> Vec<u8> {
    let mut w = W(Vec::new());
    w.0.extend(if r.chance(2) { *b"PNT1" } else { PATCH_MAGIC });
    w.u16(1);
    let n = r.below(8) as u32;
    w.u32(if r.chance(2) { n + 1 } else { n });
    for _ in 0..n {
        let op = if r.chance(2) { [0u8, 6, 9][r.below(3) as usize] } else { 1 + r.below(5) as u8 };
        w.u8(op);
        let id = if r.chance(4) { 0 } else { 1 + r.below(6) };
        match op {
            1 => { let parent = r.below(4); let index = r.below(3) as u32; raw_node(r, &mut w, id, parent, index) }
            2 | 5 => w.u64(id),
            3 => { w.u64(id); w.u16(if r.chance(30) { 1 } else { raw_key(r) }); if r.chance(30) { w.u8(2) } else if r.chance(3) { w.u8(7) } else { w.u8(1); raw_value(r, &mut w) } }
            4 => { w.u64(id); w.u64(r.below(5)); w.u32(r.below(4) as u32) }
            _ => {}
        }
    }
    if r.chance(3) { w.u8(1); }
    let mut bytes = w.0;
    if r.chance(4) { let cut = r.below(bytes.len() as u64) as usize; bytes.truncate(cut); }
    bytes
}
fn raw_batch(r: &mut Rng) -> Vec<u8> {
    let mut w = W(Vec::new());
    w.0.extend(if r.chance(2) { *b"PNP1" } else { BATCH_MAGIC });
    w.u16(1);
    let n = r.below(8) as u32;
    w.u32(n);
    for _ in 0..n {
        let op = if r.chance(2) { [0u8, 7][r.below(2) as usize] } else { 1 + r.below(6) as u8 };
        w.u8(op);
        let id = r.below(6);
        match op {
            1 => { let parent = r.below(4); let index = r.below(3) as u32; raw_node(r, &mut w, id, parent, index) }
            2 | 6 => w.u64(id),
            3 => { w.u64(id); w.u16(raw_key(r)); if r.chance(30) { w.u8(2) } else { w.u8(1); raw_value(r, &mut w) } }
            4 => { w.u64(id); w.u64(r.below(5)); w.u32(r.below(4) as u32) }
            5 => { w.u64(id); for _ in 0..4 { let f: f32 = [0.0, -0.0, 12.5, -34.0, 1e-40, f32::NAN, f32::INFINITY, -1.0, 390.0][{ let m = if r.chance(10) { 9 } else { 5 }; r.below(m) as usize }]; w.u32(f.to_bits()); } }
            _ => {}
        }
    }
    let mut bytes = w.0;
    if r.chance(4) { let cut = r.below(bytes.len() as u64) as usize; bytes.truncate(cut); }
    bytes
}

fn special_trees() -> Vec<Vec<u8>> {
    let mut out = Vec::new();
    let tree = |root: u64, nodes: &[(u64, u64, u32)]| {
        let mut w = W(Vec::new());
        w.0.extend(TREE_MAGIC); w.u16(1); w.u64(root); w.u32(nodes.len() as u32);
        for (id, parent, index) in nodes { w.u64(*id); w.u64(*parent); w.u32(*index); w.u8(11); w.u16(0); }
        w.0
    };
    out.push(tree(1, &[(1, 0, 0), (2, 3, 0), (3, 2, 0)]));
    out.push(tree(1, &[(1, 0, 0), (2, 2, 0)]));
    out.push(tree(5, &[(5, 0, 0), (1, 5, 0), (9, 1, 0), (3, 9, 0), (2, 1, 1)]));
    for depth in [511u64, 512, 513] {
        let nodes: Vec<(u64, u64, u32)> = (1..=depth + 1).map(|id| (id, id - 1, 0)).collect();
        out.push(tree(1, &nodes));
    }
    let reversed: Vec<(u64, u64, u32)> = (1..=600u64).rev().map(|id| (id, id - 1, 0)).collect();
    out.push(tree(1, &reversed));
    for count in [128u16, 129] {
        let mut w = W(Vec::new());
        w.0.extend(TREE_MAGIC); w.u16(1); w.u64(1); w.u32(1);
        w.u64(1); w.u64(0); w.u32(0); w.u8(1); w.u16(count);
        for k in 1..=count { w.u16(k); w.u8(4); w.u8(1); }
        out.push(w.0);
    }
    out
}

fn layout_units_cases() {
    let values: [f32; 16] = [0.0, -0.0, 0.5, 0.0078125, 0.0078124, 1.0 / 3.0, 10.4, -10.4, 99.99, 1e7, 3.3e38,
        -0.5, f32::NAN, f32::INFINITY, 12.3456, 0.015625];
    let mut r = Rng(0xD1B54A32D192ED03);
    for i in 0..300 {
        let mut f = [0.0f32; 4];
        for v in &mut f {
            *v = if i < 64 || r.chance(30) { values[r.below(16) as usize] } else { (r.below(400_000) as f32 - 100_000.0) / 97.0 };
        }
        let layout = Layout { x: f[0], y: f[1], width: f[2], height: f[3] };
        let snapped = layout.layout_units();
        let input: Vec<u8> = f.iter().flat_map(|v| v.to_bits().to_le_bytes()).collect();
        println!("U\t{}\t{:08x},{:08x},{:08x},{:08x}", hex(&input), snapped.x.to_bits(), snapped.y.to_bits(),
            snapped.width.to_bits(), snapped.height.to_bits());
    }
}
fn main() {
    layout_units_cases();
    for input in special_trees() {
        match Tree::decode(&input) {
            Ok(t) => { let re = t.encode().map(|b| hex(&b)).unwrap_or_else(|e| format!("!{e:?}")); println!("T\t{}\tok\t{}\t{}", hex(&input), tree_dump(&t), re) }
            Err(e) => println!("T\t{}\terr\t{:?}\t-", hex(&input), e),
        }
    }
    let mut r = Rng(0x9E3779B97F4A7C15);
    let cases: usize = std::env::args().nth(1).map_or(600, |v| v.parse().unwrap());
    for i in 0..cases {
        match i % 3 {
            0 => {
                let input = raw_tree(&mut r);
                match Tree::decode(&input) {
                    Ok(t) => { let re = t.encode().map(|b| hex(&b)).unwrap_or_else(|e| format!("!{e:?}")); println!("T\t{}\tok\t{}\t{}", hex(&input), tree_dump(&t), re) }
                    Err(e) => println!("T\t{}\terr\t{:?}\t-", hex(&input), e),
                }
            }
            1 => {
                let input = raw_patch(&mut r);
                match Patch::decode(&input) {
                    Ok(p) => { let re = p.encode().map(|b| hex(&b)).unwrap_or_else(|e| format!("!{e:?}")); println!("P\t{}\tok\t{}\t{}", hex(&input), patch_dump(&p), re) }
                    Err(e) => println!("P\t{}\terr\t{:?}\t-", hex(&input), e),
                }
            }
            _ => {
                let input = raw_batch(&mut r);
                match decode_batch(&input) {
                    Ok(b) => { let re = encode_batch(&b).map(|x| hex(&x)).unwrap_or_else(|e| format!("!{e:?}")); println!("B\t{}\tok\t{}\t{}", hex(&input), batch_dump(&b), re) }
                    Err(e) => println!("B\t{}\terr\t{:?}\t-", hex(&input), e),
                }
            }
        }
    }
}
