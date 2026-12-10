import Foundation
import PamNative
import UIKit

public final class BadgeViewFactory: NativeViewFactory {
    public init() {}

    public func create(context: AnyObject?, emit: @escaping (Data) -> Void) -> UIView {
        let badge = BadgeLabel(frame: .zero)
        badge.onPress = {
            if let payload = try? WireMap.encode(["pressed": .flag(true)]) {
                emit(payload)
            }
        }
        return badge
    }

    public func update(view: UIView, properties: [String: WireValue]) {
        guard let badge = view as? BadgeLabel else { return }
        if case let .text(label)? = properties["label"] {
            badge.text = label
        } else {
            badge.text = "Pam Native plugin"
        }
        if case let .flag(enabled)? = properties["enabled"] {
            badge.isUserInteractionEnabled = enabled
        } else {
            badge.isUserInteractionEnabled = true
        }
    }

    public func release(view: UIView) {
        (view as? BadgeLabel)?.onPress = nil
    }
}

/// The Android badge's look: white bold text on violet, 12/6 pt padding; a tap emits `pressed`.
final class BadgeLabel: UILabel {
    var onPress: (() -> Void)?

    override init(frame: CGRect) {
        super.init(frame: frame)
        textColor = .white
        backgroundColor = UIColor(red: 91 / 255, green: 72 / 255, blue: 190 / 255, alpha: 1)
        font = .boldSystemFont(ofSize: UIFont.labelFontSize)
        isUserInteractionEnabled = true
        addGestureRecognizer(UITapGestureRecognizer(target: self, action: #selector(pressed)))
    }

    required init?(coder: NSCoder) {
        nil
    }

    override var intrinsicContentSize: CGSize {
        let size = super.intrinsicContentSize
        return CGSize(width: size.width + 24, height: size.height + 12)
    }

    override func drawText(in rect: CGRect) {
        super.drawText(in: rect.insetBy(dx: 12, dy: 6))
    }

    @objc private func pressed() {
        onPress?()
    }
}
