// Frame pacing of the app it is loaded into, for the simulator benchmark of
// UITests/ContractBenchmarkTests.swift (board #725).
//
// The simulator records no hitch metric for XCTOSSignpostMetric (only the
// scroll duration; hitch time ratio, hitch count and frame rate need a
// device), so the UI test injects this library into the measured app with
// DYLD_INSERT_LIBRARIES, the same binary into the PAM showcase and into the
// UIKit app, and nothing ships in the runtime or the SDK.
//
// PAM_BENCH_FRAME_PROBE names the output file. Each measured iteration has a
// number: the UI test writes it to "<file>.next" and posts the Darwin
// notification dev.pam.bench.frames.start; the probe adds a CADisplayLink to
// the main run loop and writes "<file>.<n>.started". On
// dev.pam.bench.frames.stop it removes the link and writes "<file>.<n>"
// (JSON, atomically), which the UI test waits for before the next iteration
// starts, so no window spans two iterations and no iteration reads
// another's numbers:
//   frames          display link callbacks in the window
//   hitches         callbacks that came later than half a frame after the
//                   previous callback's targetTimestamp
//   hitchTimeMs     the sum of those delays
//   windowMs        from the first callback to the last one
//   maxDelayMs      the longest delay
//   frameIntervalMs the display's frame interval (targetTimestamp - timestamp)
//   hitchTimeRatioMsPerS  hitchTimeMs / windowMs * 1000, the definition of
//                   XCTest's hitch time ratio
//   scrolledPt      with PAM_BENCH_FRAME_PROBE_SCROLL_LABEL set, how far the
//                   UIScrollView with that accessibility label moved in the
//                   window (sum of the contentOffset change of every frame);
//                   -1 when no such scroll view is shown (in a window, with
//                   no hidden or transparent ancestor). The UI test
//                   fails an iteration that did not scroll, so a swipe that
//                   missed the list never reads as a smooth scroll. Both
//                   lists are scroll views: UITableView in the UIKit app,
//                   PamVirtualListView in the showcase.
//   scrollView      with the scroll label set, why a list did or did not
//                   move: how many shown scroll views carry the label and
//                   how many are hidden by themselves or an ancestor; for
//                   the first shown one, its class, frame in its window,
//                   accessibility frame, bounds, contentSize, adjusted
//                   insets, whether scrolling and touches are on (its own
//                   and its ancestors'), the class of the view a touch at
//                   its center hits and whether that view is inside it (all
//                   read at start), and the frames of the window in which it
//                   was tracking a touch, dragging or decelerating.
//
// A display link callback runs on the main thread, so a late callback is a
// main thread that missed a frame: what XCTest counts as a commit hitch. A
// render server hitch (a frame committed on time and drawn late) is not
// seen; on a device, XCTOSSignpostMetric reports both.
#import <Foundation/Foundation.h>
#import <QuartzCore/QuartzCore.h>
#import <UIKit/UIKit.h>
#import <notify.h>

static NSString *const PAMStartName = @"dev.pam.bench.frames.start";
static NSString *const PAMStopName = @"dev.pam.bench.frames.stop";

@interface PAMFrameProbe : NSObject
@property(nonatomic, copy) NSString *output;
@property(nonatomic, strong) CADisplayLink *link;
@property(nonatomic) CFTimeInterval first;
@property(nonatomic) CFTimeInterval last;
@property(nonatomic) CFTimeInterval previousTarget;
@property(nonatomic) CFTimeInterval interval;
@property(nonatomic) NSUInteger frames;
@property(nonatomic) NSUInteger hitches;
@property(nonatomic) double hitchTime;
@property(nonatomic) double maxDelay;
@property(nonatomic, copy) NSString *scrollLabel;
@property(nonatomic, weak) UIScrollView *scrollView;
@property(nonatomic) CGPoint lastOffset;
@property(nonatomic) double scrolled;
@property(nonatomic) NSUInteger moving;
@property(nonatomic) NSUInteger notShown;
@property(nonatomic, copy) NSString *iteration;
@property(nonatomic, copy) NSDictionary *scrollViewState;
@end

@implementation PAMFrameProbe

- (void)start {
    [self.link invalidate];
    self.frames = 0;
    self.hitches = 0;
    self.hitchTime = 0;
    self.maxDelay = 0;
    self.first = 0;
    self.last = 0;
    self.previousTarget = 0;
    self.interval = 0;
    self.scrolled = 0;
    self.moving = 0;
    NSString *next = [NSString stringWithContentsOfFile:[self.output stringByAppendingString:@".next"]
                                               encoding:NSUTF8StringEncoding
                                                  error:nil];
    self.iteration = [next stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet] ?: @"0";
    NSMutableArray<UIScrollView *> *found = [NSMutableArray array];
    if (self.scrollLabel.length > 0) {
        [self collectScrollViews:found];
    }
    self.scrollView = found.firstObject;
    self.scrollViewState = self.scrollLabel.length > 0 ? [self describe:self.scrollView matches:found.count] : nil;
    self.lastOffset = self.scrollView.contentOffset;
    [[NSFileManager defaultManager] removeItemAtPath:[self iterationOutput] error:nil];
    self.link = [CADisplayLink displayLinkWithTarget:self selector:@selector(frame:)];
    [self.link addToRunLoop:[NSRunLoop mainRunLoop] forMode:NSRunLoopCommonModes];
    [self write:@{@"started": @YES} to:[[self iterationOutput] stringByAppendingString:@".started"]];
}

- (NSString *)iterationOutput {
    return [NSString stringWithFormat:@"%@.%@", self.output, self.iteration];
}

// JSON has no infinity (CGRectNull's origin): NSJSONSerialization would
// raise in the measured app.
static NSNumber *jsonNumber(CGFloat value) {
    return isfinite(value) ? @(value) : @(-1);
}

static NSArray<NSNumber *> *rect(CGRect r) {
    return @[jsonNumber(r.origin.x), jsonNumber(r.origin.y), jsonNumber(r.size.width), jsonNumber(r.size.height)];
}

- (NSDictionary *)describe:(UIScrollView *)scrollView matches:(NSUInteger)matches {
    if (scrollView == nil) {
        return @{@"matches": @0, @"notShown": @(self.notShown)};
    }
    UIWindow *window = scrollView.window;
    CGRect frame = [scrollView convertRect:scrollView.bounds toView:nil];
    CGPoint center = CGPointMake(CGRectGetMidX(frame), CGRectGetMidY(frame));
    UIView *hit = [window hitTest:center withEvent:nil];
    NSString *blockedBy = @"";
    for (UIView *view = scrollView; view != nil; view = view.superview) {
        if (!view.userInteractionEnabled) {
            blockedBy = NSStringFromClass([view class]);
            break;
        }
    }
    UIEdgeInsets insets = scrollView.adjustedContentInset;
    return @{
        @"matches": @(matches),
        @"notShown": @(self.notShown),
        @"class": NSStringFromClass([scrollView class]),
        @"frameInWindow": rect(frame),
        @"windowBounds": rect(window.bounds),
        @"accessibilityFrame": rect(scrollView.accessibilityFrame),
        @"bounds": rect(scrollView.bounds),
        @"contentSize": @[@(scrollView.contentSize.width), @(scrollView.contentSize.height)],
        @"adjustedInsets": @[@(insets.top), @(insets.left), @(insets.bottom), @(insets.right)],
        @"scrollEnabled": @(scrollView.scrollEnabled),
        @"panEnabled": @(scrollView.panGestureRecognizer.enabled),
        @"interactionBlockedBy": blockedBy,
        @"hitClass": hit != nil ? NSStringFromClass([hit class]) : @"",
        @"hitInside": @(hit != nil && [hit isDescendantOfView:scrollView]),
    };
}

- (void)frame:(CADisplayLink *)link {
    CFTimeInterval now = link.timestamp;
    CFTimeInterval interval = link.targetTimestamp - link.timestamp;
    if (interval > 0) {
        self.interval = interval;
    }
    if (self.frames == 0) {
        self.first = now;
    } else if (self.previousTarget > 0) {
        double delay = now - self.previousTarget;
        if (delay > self.interval / 2) {
            self.hitches += 1;
            self.hitchTime += delay;
        }
        if (delay > self.maxDelay) {
            self.maxDelay = delay;
        }
    }
    UIScrollView *scrollView = self.scrollView;
    if (scrollView != nil) {
        CGPoint offset = scrollView.contentOffset;
        self.scrolled += fabs(offset.x - self.lastOffset.x) + fabs(offset.y - self.lastOffset.y);
        self.lastOffset = offset;
        if (scrollView.isTracking || scrollView.isDragging || scrollView.isDecelerating) {
            self.moving += 1;
        }
    }
    self.frames += 1;
    self.last = now;
    self.previousTarget = link.targetTimestamp;
}

- (void)stop {
    if (self.link == nil) {
        return;
    }
    [self.link invalidate];
    self.link = nil;
    double scrolled = self.scrollLabel.length == 0 ? 0 : (self.scrollView != nil ? self.scrolled : -1);
    double window = self.frames > 1 ? self.last - self.first : 0;
    NSMutableDictionary *result = [@{
        @"frames": @(self.frames),
        @"hitches": @(self.hitches),
        @"hitchTimeMs": @(self.hitchTime * 1000),
        @"windowMs": @(window * 1000),
        @"maxDelayMs": @(self.maxDelay * 1000),
        @"frameIntervalMs": @(self.interval * 1000),
        @"hitchTimeRatioMsPerS": @(window > 0 ? self.hitchTime * 1000 / window : 0),
        @"scrolledPt": @(scrolled),
    } mutableCopy];
    if (self.scrollViewState != nil) {
        NSMutableDictionary *state = [self.scrollViewState mutableCopy];
        state[@"movingFrames"] = @(self.moving);
        result[@"scrollView"] = state;
    }
    [self write:result to:[self iterationOutput]];
}

// In a window, and neither it nor an ancestor hidden or transparent: a
// route mounted ahead of time or kept below the top one can hold a copy of
// the list that no touch reaches.
static BOOL shown(UIView *view) {
    if (view.window == nil) {
        return NO;
    }
    for (UIView *current = view; current != nil; current = current.superview) {
        if (current.hidden || current.alpha < 0.01) {
            return NO;
        }
    }
    return YES;
}

- (void)collectScrollViews:(NSMutableArray<UIScrollView *> *)found {
    self.notShown = 0;
    for (UIScene *scene in UIApplication.sharedApplication.connectedScenes) {
        if (![scene isKindOfClass:[UIWindowScene class]]) {
            continue;
        }
        for (UIWindow *window in ((UIWindowScene *)scene).windows) {
            [self collectScrollViewsIn:window into:found];
        }
    }
}

- (void)collectScrollViewsIn:(UIView *)view into:(NSMutableArray<UIScrollView *> *)found {
    if ([view isKindOfClass:[UIScrollView class]] && [view.accessibilityLabel isEqualToString:self.scrollLabel]) {
        if (shown(view)) {
            [found addObject:(UIScrollView *)view];
        } else {
            self.notShown += 1;
        }
    }
    for (UIView *child in view.subviews) {
        [self collectScrollViewsIn:child into:found];
    }
}

- (void)write:(NSDictionary *)values to:(NSString *)path {
    NSData *data = [NSJSONSerialization dataWithJSONObject:values options:0 error:nil];
    if (![data writeToFile:path atomically:YES]) {
        NSLog(@"PAMFrameProbe: cannot write %@", path);
    }
}

@end

static PAMFrameProbe *probe;

static void observe(NSString *name, void (^handler)(void)) {
    int token = 0;
    uint32_t status = notify_register_dispatch(name.UTF8String, &token, dispatch_get_main_queue(), ^(int t) {
        (void)t;
        handler();
    });
    if (status != NOTIFY_STATUS_OK) {
        NSLog(@"PAMFrameProbe: notify_register_dispatch(%@) failed: %u", name, status);
    }
}

__attribute__((constructor)) static void PAMFrameProbeLoad(void) {
    NSString *output = NSProcessInfo.processInfo.environment[@"PAM_BENCH_FRAME_PROBE"];
    if (output.length == 0) {
        return;
    }
    probe = [PAMFrameProbe new];
    probe.output = output;
    probe.scrollLabel = NSProcessInfo.processInfo.environment[@"PAM_BENCH_FRAME_PROBE_SCROLL_LABEL"];
    observe(PAMStartName, ^{ [probe start]; });
    observe(PAMStopName, ^{ [probe stop]; });
}
