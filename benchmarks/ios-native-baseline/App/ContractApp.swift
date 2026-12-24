import UIKit

// The screens of benchmarks/mobile/contract.json as a plain UIKit app: the
// showcase gallery (launch screen), its technical lab and the 10,000-row
// list. The accessibility labels are the contract's targets, so the same UI
// test drives this app and the showcase. Keep the screens in step with
// examples/showcase and benchmarks/baseline/android/contract.

@main
final class ContractAppDelegate: UIResponder, UIApplicationDelegate {
    func application(
        _ application: UIApplication,
        configurationForConnecting connectingSceneSession: UISceneSession,
        options: UIScene.ConnectionOptions
    ) -> UISceneConfiguration {
        let configuration = UISceneConfiguration(name: nil, sessionRole: connectingSceneSession.role)
        configuration.delegateClass = ContractSceneDelegate.self
        return configuration
    }
}

final class ContractSceneDelegate: UIResponder, UIWindowSceneDelegate {
    var window: UIWindow?

    func scene(
        _ scene: UIScene,
        willConnectTo session: UISceneSession,
        options connectionOptions: UIScene.ConnectionOptions
    ) {
        guard let scene = scene as? UIWindowScene else { return }
        let navigation = UINavigationController(rootViewController: GalleryViewController())
        navigation.setNavigationBarHidden(true, animated: false)
        let window = UIWindow(windowScene: scene)
        window.rootViewController = navigation
        window.makeKeyAndVisible()
        self.window = window
    }
}

private func color(_ argb: UInt32) -> UIColor {
    UIColor(
        red: CGFloat((argb >> 16) & 0xFF) / 255,
        green: CGFloat((argb >> 8) & 0xFF) / 255,
        blue: CGFloat(argb & 0xFF) / 255,
        alpha: CGFloat((argb >> 24) & 0xFF) / 255
    )
}

private func label(
    _ text: String,
    height: CGFloat,
    color textColor: UInt32,
    size: CGFloat,
    bold: Bool = false,
    lines: Int = 1
) -> UILabel {
    let view = UILabel()
    view.text = text
    view.textColor = color(textColor)
    view.font = bold ? .boldSystemFont(ofSize: size) : .systemFont(ofSize: size)
    view.numberOfLines = lines
    view.heightAnchor.constraint(equalToConstant: height).isActive = true
    return view
}

private func stack(_ views: [UIView], axis: NSLayoutConstraint.Axis, spacing: CGFloat) -> UIStackView {
    let view = UIStackView(arrangedSubviews: views)
    view.axis = axis
    view.spacing = spacing
    return view
}

/// A dark, vertically scrolling page inside the safe area, like the
/// showcase's SafeAreaView > ScrollView > Column(padding: 20).
private func scrollingPage(in controller: UIViewController, background: UInt32, spacing: CGFloat, rows: [UIView]) {
    controller.view.backgroundColor = color(background)
    let scroll = UIScrollView()
    scroll.translatesAutoresizingMaskIntoConstraints = false
    controller.view.addSubview(scroll)
    let column = stack(rows, axis: .vertical, spacing: spacing)
    column.translatesAutoresizingMaskIntoConstraints = false
    scroll.addSubview(column)
    let guide = controller.view.safeAreaLayoutGuide
    NSLayoutConstraint.activate([
        scroll.topAnchor.constraint(equalTo: guide.topAnchor),
        scroll.bottomAnchor.constraint(equalTo: guide.bottomAnchor),
        scroll.leadingAnchor.constraint(equalTo: guide.leadingAnchor),
        scroll.trailingAnchor.constraint(equalTo: guide.trailingAnchor),
        column.topAnchor.constraint(equalTo: scroll.contentLayoutGuide.topAnchor, constant: 20),
        column.bottomAnchor.constraint(equalTo: scroll.contentLayoutGuide.bottomAnchor, constant: -20),
        column.leadingAnchor.constraint(equalTo: scroll.frameLayoutGuide.leadingAnchor, constant: 20),
        column.trailingAnchor.constraint(equalTo: scroll.frameLayoutGuide.trailingAnchor, constant: -20),
    ])
}

private final class Tile: UIView {
    init(background: UInt32, radius: CGFloat, padding: CGFloat, border: UInt32? = nil, content: UIView) {
        super.init(frame: .zero)
        backgroundColor = color(background)
        layer.cornerRadius = radius
        layer.cornerCurve = .continuous
        if let border {
            layer.borderWidth = 1
            layer.borderColor = color(border).cgColor
        }
        content.translatesAutoresizingMaskIntoConstraints = false
        addSubview(content)
        NSLayoutConstraint.activate([
            content.topAnchor.constraint(equalTo: topAnchor, constant: padding),
            content.bottomAnchor.constraint(equalTo: bottomAnchor, constant: -padding),
            content.leadingAnchor.constraint(equalTo: leadingAnchor, constant: padding),
            content.trailingAnchor.constraint(equalTo: trailingAnchor, constant: -padding),
        ])
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { nil }
}

final class GalleryViewController: UIViewController {
    override var preferredStatusBarStyle: UIStatusBarStyle { .lightContent }

    override func viewDidLoad() {
        super.viewDidLoad()
        let lab = UIButton(type: .system)
        lab.setTitle("LAB", for: .normal)
        lab.setTitleColor(color(0xFFB7_C5D8), for: .normal)
        lab.titleLabel?.font = .boldSystemFont(ofSize: 12)
        lab.backgroundColor = color(0xFF14_2235)
        lab.layer.cornerRadius = 16
        lab.accessibilityLabel = "Open the technical lab"
        lab.addTarget(self, action: #selector(openLab), for: .touchUpInside)
        NSLayoutConstraint.activate([
            lab.widthAnchor.constraint(equalToConstant: 52),
            lab.heightAnchor.constraint(equalToConstant: 52),
        ])
        let header = stack([
            stack([
                label("PAM NATIVE GALLERY", height: 24, color: 0xFF63_E6BE, size: 11, bold: true),
                label("PHP that feels impossible.", height: 32, color: 0xFFF7_FAFC, size: 22, bold: true),
            ], axis: .vertical, spacing: 0),
            lab,
        ], axis: .horizontal, spacing: 12)
        header.alignment = .center
        header.heightAnchor.constraint(equalToConstant: 56).isActive = true

        let stats = stack([
            stat("5.8 MiB", "APK benchmark"),
            stat("408 ms", "fully drawn"),
        ], axis: .horizontal, spacing: 8)
        stats.distribution = .fillEqually
        stats.heightAnchor.constraint(equalToConstant: 64).isActive = true
        let hero = Tile(background: 0xFF10_263A, radius: 24, padding: 20, content: stack([
            label("TRULY NATIVE · ZERO JAVASCRIPT", height: 24, color: 0xFF63_E6BE, size: 13, bold: true),
            label("Four products. One persistent PHP runtime.", height: 136, color: 0xFFFF_FFFF, size: 30, bold: true, lines: 0),
            label(
                "Open each experience and interact with it. Every control below is native and reconciled by the C engine.",
                height: 72, color: 0xFFB7_C5D8, size: 15, lines: 0
            ),
            stats,
        ], axis: .vertical, spacing: 8))
        hero.layer.borderWidth = 1
        hero.layer.borderColor = color(0xFF24_4158).cgColor

        let footer = label("Android API 26–36 · iOS UIKit · PHP 8.5 · C", height: 42, color: 0xFF71_859D, size: 12)
        footer.textAlignment = .center
        scrollingPage(in: self, background: 0xFF08_111F, spacing: 16, rows: [
            header,
            hero,
            label("Choose an experience", height: 30, color: 0xFFF7_FAFC, size: 18, bold: true),
            experience("Open local marketplace", 0xFFFF_F2E8, 0xFFFF_6B21, "GO", "Local marketplace",
                       "Discovery, catalog and ordering with instant feedback.", 0xFF41_170A, 0xFF89_513A),
            experience("Open offline finance dashboard", 0xFFEA_F2FF, 0xFF2D_6CDF, "$", "Offline finance",
                       "Balance, insights and activity available without a network.", 0xFF10_2B55, 0xFF52_6C91),
            experience("Open media chat", 0xFFE9_FBF4, 0xFF17_A673, "CH", "Media chat",
                       "Native composer with optimistic updates driven by PHP.", 0xFF0D_4938, 0xFF49_766A),
            experience("Open field operations", 0xFFFF_F8D9, 0xFFB9_8A00, "OP", "Field operations",
                       "Routes, capture and resilient synchronization.", 0xFF49_3A08, 0xFF76_6A3D),
            footer,
        ])
    }

    @objc private func openLab() {
        navigationController?.pushViewController(LabViewController(), animated: true)
    }

    private func stat(_ value: String, _ caption: String) -> UIView {
        Tile(background: 0xFF16_3149, radius: 14, padding: 10, content: stack([
            label(value, height: 25, color: 0xFFFF_FFFF, size: 19, bold: true),
            label(caption, height: 20, color: 0xFF8F_A8C0, size: 12),
        ], axis: .vertical, spacing: 0))
    }

    // swiftlint:disable:next function_parameter_count
    private func experience(
        _ description: String,
        _ background: UInt32,
        _ accent: UInt32,
        _ badge: String,
        _ title: String,
        _ subtitle: String,
        _ titleColor: UInt32,
        _ subtitleColor: UInt32
    ) -> UIView {
        let mark = label(badge, height: 58, color: 0xFFFF_FFFF, size: 20, bold: true)
        mark.textAlignment = .center
        mark.backgroundColor = color(accent)
        mark.layer.cornerRadius = 18
        mark.layer.masksToBounds = true
        mark.widthAnchor.constraint(equalToConstant: 58).isActive = true
        let chevron = label("›", height: 58, color: accent, size: 22, bold: true)
        chevron.widthAnchor.constraint(equalToConstant: 24).isActive = true
        let text = stack([
            label(title, height: 23, color: titleColor, size: 17, bold: true),
            label(subtitle, height: 39, color: subtitleColor, size: 13, lines: 2),
        ], axis: .vertical, spacing: 3)
        let row = stack([mark, text, chevron], axis: .horizontal, spacing: 14)
        row.alignment = .top
        let tile = Tile(background: background, radius: 20, padding: 16, content: row)
        tile.heightAnchor.constraint(equalToConstant: 116).isActive = true
        tile.isAccessibilityElement = true
        tile.accessibilityLabel = description
        tile.accessibilityTraits = .button
        return tile
    }
}

final class LabViewController: UIViewController {
    private var count = 0
    private let counter = UIButton(type: .system)
    private let greeting = label("Hello, PHP.", height: 32, color: 0xFFF8_FAFC, size: 17)

    override var preferredStatusBarStyle: UIStatusBarStyle { .lightContent }

    override func viewDidLoad() {
        super.viewDidLoad()
        style(counter, title: "Patch #0", background: 0xFF22_C55E, foreground: 0xFF05_2E16)
        counter.accessibilityLabel = "benchmark-counter"
        counter.addTarget(self, action: #selector(patch), for: .touchUpInside)
        let list = UIButton(type: .system)
        style(list, title: "10K list", background: 0xFF33_4155, foreground: 0xFFF8_FAFC)
        list.accessibilityLabel = "benchmark-list-route"
        list.addTarget(self, action: #selector(openList), for: .touchUpInside)
        let actions = stack([counter, list], axis: .horizontal, spacing: 10)
        actions.distribution = .fillEqually
        actions.heightAnchor.constraint(equalToConstant: 52).isActive = true
        // The benchmark presses only the counter and the list button. The
        // other controls are here so this lab lays out and keeps the same
        // views as the showcase's: their routes and services are not part
        // of the contract, so they have no action.
        let stream = UIButton(type: .system)
        style(stream, title: "PHP stream", background: 0xFF33_4155, foreground: 0xFFF8_FAFC, bold: false)
        stream.accessibilityLabel = "benchmark-stream-route"
        let images = UIButton(type: .system)
        style(images, title: "Photo list", background: 0xFF33_4155, foreground: 0xFFF8_FAFC, bold: false)
        images.accessibilityLabel = "benchmark-images-route"
        let routes = stack([stream, images], axis: .horizontal, spacing: 10)
        routes.distribution = .fillEqually
        routes.heightAnchor.constraint(equalToConstant: 44).isActive = true
        let stats = stack([
            stat("10K", "recycled rows"),
            stat("UI", "native thread"),
        ], axis: .horizontal, spacing: 10)
        stats.distribution = .fillEqually
        stats.heightAnchor.constraint(equalToConstant: 84).isActive = true
        let tags = UIButton(type: .system)
        style(tags, title: "Tags, classes, props and slots", background: 0xFF1E_293B, foreground: 0xFFF8_FAFC, bold: false)
        tags.layer.borderWidth = 1
        tags.layer.borderColor = color(0xFF47_5569).cgColor
        tags.heightAnchor.constraint(equalToConstant: 50).isActive = true
        scrollingPage(in: self, background: 0xFF0F_172A, spacing: 10, rows: [
            label("PAM NATIVE LAB", height: 28, color: 0xFF86_EFAC, size: 13, bold: true),
            actions,
            routes,
            label("PHP logic. Native pixels.", height: 76, color: 0xFFF8_FAFC, size: 30, bold: true, lines: 0),
            label("Real Android views, persistent PHP and incremental C diffing.", height: 52,
                  color: 0xFFCB_D5E1, size: 15, lines: 0),
            stats,
            nameField(),
            tags,
            greeting,
            plainButton("Test HTTPS"),
            label("HTTP has not run yet.", height: 28, color: 0xFFCB_D5E1, size: 13),
            plainButton("Persist counter"),
            label("Storage has not run yet.", height: 28, color: 0xFFCB_D5E1, size: 13),
            plainButton("Run Singularity local flow"),
            label("Local-first and in-process HTTP are ready.", height: 36, color: 0xFF86_EFAC, size: 13),
        ])
    }

    private func stat(_ value: String, _ caption: String) -> UIView {
        Tile(background: 0xFF1E_293B, radius: 12, padding: 12, border: 0xFF47_5569, content: stack([
            label(value, height: 32, color: 0xFF86_EFAC, size: 22, bold: true),
            label(caption, height: 24, color: 0xFFCB_D5E1, size: 13),
        ], axis: .vertical, spacing: 2))
    }

    /// The showcase's name input: its text drives the greeting below it.
    private func nameField() -> UITextField {
        let field = UITextField()
        field.text = "PHP"
        field.placeholder = "Your name"
        field.accessibilityLabel = "Your name"
        field.textColor = color(0xFFF8_FAFC)
        field.backgroundColor = color(0xFF1E_293B)
        field.layer.cornerRadius = 10
        field.layer.borderWidth = 1
        field.layer.borderColor = color(0xFF47_5569).cgColor
        field.leftView = UIView(frame: CGRect(x: 0, y: 0, width: 14, height: 1))
        field.leftViewMode = .always
        field.rightView = UIView(frame: CGRect(x: 0, y: 0, width: 14, height: 1))
        field.rightViewMode = .always
        field.heightAnchor.constraint(equalToConstant: 52).isActive = true
        field.addTarget(self, action: #selector(nameChanged(_:)), for: .editingChanged)
        return field
    }

    private func plainButton(_ title: String) -> UIButton {
        let button = UIButton(type: .system)
        button.setTitle(title, for: .normal)
        button.heightAnchor.constraint(equalToConstant: 48).isActive = true
        return button
    }

    @objc private func nameChanged(_ field: UITextField) {
        greeting.text = "Hello, \(field.text ?? "")."
    }

    private func style(_ button: UIButton, title: String, background: UInt32, foreground: UInt32, bold: Bool = true) {
        button.setTitle(title, for: .normal)
        button.setTitleColor(color(foreground), for: .normal)
        button.titleLabel?.font = bold ? .boldSystemFont(ofSize: 15) : .systemFont(ofSize: 15)
        button.backgroundColor = color(background)
        button.layer.cornerRadius = 10
    }

    @objc private func patch() {
        count += 1
        counter.setTitle("Patch #\(count)", for: .normal)
    }

    @objc private func openList() {
        navigationController?.pushViewController(DetailsViewController(), animated: true)
    }
}

/// contract.json virtualizedListScroll: 10,000 recycled 48 pt rows.
final class DetailsViewController: UIViewController, UITableViewDataSource {
    private static let rows = 10_000
    private static let labels = (1...rows).map { "Virtualized native row #\($0)" }

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = .white
        let back = UIButton(type: .system)
        back.setTitle("Back", for: .normal)
        back.accessibilityLabel = "benchmark-back"
        back.addTarget(self, action: #selector(goBack), for: .touchUpInside)
        back.widthAnchor.constraint(equalToConstant: 96).isActive = true
        let title = UILabel()
        title.text = "10,000 native rows"
        title.font = .systemFont(ofSize: 20)
        let header = stack([back, title], axis: .horizontal, spacing: 12)
        header.heightAnchor.constraint(equalToConstant: 52).isActive = true
        // The showcase loads a remote hero here; the contract runs offline,
        // so both apps keep an empty 160 pt slot.
        let hero = UIView()
        hero.heightAnchor.constraint(equalToConstant: 160).isActive = true
        let table = UITableView(frame: .zero, style: .plain)
        table.rowHeight = 48
        table.estimatedRowHeight = 48
        table.dataSource = self
        table.register(UITableViewCell.self, forCellReuseIdentifier: "row")
        table.accessibilityLabel = "benchmark-large-list"
        let page = stack([header, hero, table], axis: .vertical, spacing: 8)
        page.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(page)
        let guide = view.safeAreaLayoutGuide
        NSLayoutConstraint.activate([
            page.topAnchor.constraint(equalTo: guide.topAnchor, constant: 16),
            page.bottomAnchor.constraint(equalTo: guide.bottomAnchor, constant: -16),
            page.leadingAnchor.constraint(equalTo: guide.leadingAnchor, constant: 16),
            page.trailingAnchor.constraint(equalTo: guide.trailingAnchor, constant: -16),
        ])
    }

    func tableView(_ tableView: UITableView, numberOfRowsInSection section: Int) -> Int {
        Self.rows
    }

    func tableView(_ tableView: UITableView, cellForRowAt indexPath: IndexPath) -> UITableViewCell {
        let cell = tableView.dequeueReusableCell(withIdentifier: "row", for: indexPath)
        var content = cell.defaultContentConfiguration()
        content.text = Self.labels[indexPath.row]
        content.textProperties.font = .systemFont(ofSize: 16)
        cell.contentConfiguration = content
        return cell
    }

    @objc private func goBack() {
        navigationController?.popViewController(animated: true)
    }
}
