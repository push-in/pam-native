// Frame pacing of the app it is loaded into, for the simulator benchmark of
// UITests/ContractBenchmarkTests.swift (board #725).
//
// The simulator records no hitch metric for XCTOSSignpostMetric (only the
// scroll duration; hitch time ratio, hitch count and frame rate need a
// device), so the UI test injects this library into the measured app with
// DYLD_INSERT_LIBRARIES, the same binary into the PAM showcase and into the
// UIKit app, and nothing ships in the runtime or the SDK.
//
// PAM_BENCH_FRAME_PROBE names the output file. The UI test posts the Darwin
// notification dev.pam.bench.frames.start: the probe adds a CADisplayLink to
// the main run loop and writes "<file>.started". On
// dev.pam.bench.frames.stop it removes the link and writes <file> (JSON,
// atomically):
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
//                   -1 when no such scroll view is on screen. The UI test
//                   fails an iteration that did not scroll, so a swipe that
//                   missed the list never reads as a smooth scroll. Both
//                   lists are scroll views: UITableView in the UIKit app,
//                   PamVirtualListView in the showcase.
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
    self.scrollView = self.scrollLabel.length > 0 ? [self findScrollView] : nil;
    self.lastOffset = self.scrollView.contentOffset;
    [[NSFileManager defaultManager] removeItemAtPath:self.output error:nil];
    self.link = [CADisplayLink displayLinkWithTarget:self selector:@selector(frame:)];
    [self.link addToRunLoop:[NSRunLoop mainRunLoop] forMode:NSRunLoopCommonModes];
    [self write:@{@"started": @YES} to:[self.output stringByAppendingString:@".started"]];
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
    [self write:@{
        @"frames": @(self.frames),
        @"hitches": @(self.hitches),
        @"hitchTimeMs": @(self.hitchTime * 1000),
        @"windowMs": @(window * 1000),
        @"maxDelayMs": @(self.maxDelay * 1000),
        @"frameIntervalMs": @(self.interval * 1000),
        @"hitchTimeRatioMsPerS": @(window > 0 ? self.hitchTime * 1000 / window : 0),
        @"scrolledPt": @(scrolled),
    } to:self.output];
}

- (UIScrollView *)findScrollView {
    for (UIScene *scene in UIApplication.sharedApplication.connectedScenes) {
        if (![scene isKindOfClass:[UIWindowScene class]]) {
            continue;
        }
        for (UIWindow *window in ((UIWindowScene *)scene).windows) {
            UIScrollView *found = [self scrollViewIn:window];
            if (found != nil) {
                return found;
            }
        }
    }
    return nil;
}

- (UIScrollView *)scrollViewIn:(UIView *)view {
    if ([view isKindOfClass:[UIScrollView class]] && !view.hidden && view.window != nil
        && [view.accessibilityLabel isEqualToString:self.scrollLabel]) {
        return (UIScrollView *)view;
    }
    for (UIView *child in view.subviews) {
        UIScrollView *found = [self scrollViewIn:child];
        if (found != nil) {
            return found;
        }
    }
    return nil;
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
