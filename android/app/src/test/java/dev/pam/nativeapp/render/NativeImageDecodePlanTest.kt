package dev.pam.nativeapp.render

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class NativeImageDecodePlanTest {
    @Test
    fun feedPhotoInGridCellDecodesToTheCoveringSize() {
        // 1080x1350 photo in a 360x360 px cell: sample 2 (540x675), then an
        // exact scale to 360x450, which still covers the cell.
        val plan = nativeImageDecodePlan(1080, 1350, 360, 360, IMAGE_RESIZE_AUTO, 1f)
        assertEquals(2, plan.sample)
        assertEquals(360, plan.width)
        assertEquals(450, plan.height)
        assertTrue(plan.scaled)
    }

    @Test
    fun landscapeSourceCoversAPortraitView() {
        val plan = nativeImageDecodePlan(4000, 3000, 1080, 2340, IMAGE_RESIZE_AUTO, 1f)
        assertTrue(plan.height >= 2340)
        assertTrue(plan.width >= 1080)
        assertEquals(1, plan.sample)
    }

    @Test
    fun sourceAtTheViewSizeIsDecodedAsIs() {
        val plan = nativeImageDecodePlan(1080, 1920, 1080, 1920, IMAGE_RESIZE_AUTO, 1f)
        assertEquals(NativeImageDecodePlan(1, 1080, 1920, scaled = false), plan)
        val close = nativeImageDecodePlan(1100, 1950, 1080, 1920, IMAGE_RESIZE_AUTO, 1f)
        assertFalse(close.scaled)
        assertEquals(1, close.sample)
    }

    @Test
    fun smallerSourceIsNeverUpscaled() {
        val plan = nativeImageDecodePlan(200, 100, 1080, 1080, IMAGE_RESIZE_RESIZE, 1f)
        assertEquals(NativeImageDecodePlan(1, 200, 100, scaled = false), plan)
    }

    @Test
    fun scaleAndNoneKeepTheSourceResolution() {
        assertEquals(
            NativeImageDecodePlan(1, 3000, 2000, scaled = false),
            nativeImageDecodePlan(3000, 2000, 300, 200, IMAGE_RESIZE_SCALE, 1f),
        )
        assertEquals(
            NativeImageDecodePlan(1, 3000, 2000, scaled = false),
            nativeImageDecodePlan(3000, 2000, 300, 200, IMAGE_RESIZE_NONE, 1f),
        )
    }

    @Test
    fun fullResolutionStaysWithinTheSafePixelBudget() {
        val plan = nativeImageDecodePlan(12000, 9000, 100, 100, IMAGE_RESIZE_NONE, 1f, maxPixels = 33_554_432L)
        assertEquals(2, plan.sample)
        assertTrue(plan.width.toLong() * plan.height <= 33_554_432L)
    }

    @Test
    fun tiledImagesOnlySubsample() {
        val plan = nativeImageDecodePlan(1080, 1350, 360, 360, IMAGE_RESIZE_AUTO, 1f, exactScale = false)
        assertEquals(NativeImageDecodePlan(2, 540, 675, scaled = false), plan)
    }

    @Test
    fun multiplierEnlargesTheTarget() {
        val plan = nativeImageDecodePlan(2000, 2000, 300, 300, IMAGE_RESIZE_AUTO, 2f)
        assertEquals(600, plan.width)
        assertEquals(600, plan.height)
    }

    @Test
    fun scalingIsSkippedWhenSubsamplingIsCloseEnough() {
        // 1440 / 4 = 360: the subsampled decode already is the cover size.
        val plan = nativeImageDecodePlan(1440, 1440, 360, 360, IMAGE_RESIZE_AUTO, 1f)
        assertEquals(NativeImageDecodePlan(4, 360, 360, scaled = false), plan)
    }

    @Test
    fun hardwareStorageForPhotosOnApi28AndLater() {
        assertEquals(
            NativeBitmapStorage.HARDWARE,
            nativeBitmapStorage(sdk = 31, inline = false, allowHardware = true, pixels = 360L * 450, mimeType = "image/jpeg"),
        )
        assertEquals(
            NativeBitmapStorage.ARGB_8888,
            nativeBitmapStorage(sdk = 31, inline = true, allowHardware = true, pixels = 360L * 450, mimeType = "image/png"),
        )
        assertEquals(
            NativeBitmapStorage.ARGB_8888,
            nativeBitmapStorage(sdk = 31, inline = false, allowHardware = true, pixels = 96L * 96, mimeType = "image/jpeg"),
        )
        assertEquals(
            NativeBitmapStorage.ARGB_8888,
            nativeBitmapStorage(sdk = 31, inline = false, allowHardware = false, pixels = 360L * 450, mimeType = "image/png"),
        )
    }

    @Test
    fun opaqueJpegsUseRgb565BeforeApi28() {
        assertEquals(
            NativeBitmapStorage.RGB_565,
            nativeBitmapStorage(sdk = 27, inline = false, allowHardware = true, pixels = 360L * 450, mimeType = "image/jpeg"),
        )
        assertEquals(
            NativeBitmapStorage.ARGB_8888,
            nativeBitmapStorage(sdk = 27, inline = false, allowHardware = true, pixels = 360L * 450, mimeType = "image/png"),
        )
    }

    @Test
    fun memoryCacheFollowsTheHeapClass() {
        assertEquals(32 * 1024 * 1024, nativeImageMemoryCacheBytes(256, lowRam = false))
        assertEquals(24 * 1024 * 1024, nativeImageMemoryCacheBytes(192, lowRam = false))
        assertEquals(64 * 1024 * 1024, nativeImageMemoryCacheBytes(1024, lowRam = false))
        assertEquals(8 * 1024 * 1024, nativeImageMemoryCacheBytes(128, lowRam = true))
        assertEquals(8 * 1024 * 1024, nativeImageMemoryCacheBytes(0, lowRam = false))
    }

    @Test
    fun aHiddenAppKeepsItsDecodedPhotos() {
        // UI_HIDDEN or the 5 s fallback after onStop: a quick app switch
        // must not decode every offscreen photo again (board #1351).
        assertEquals(NativeImageCacheTrim.KEEP, nativeImageCacheTrim(critical = false, hidden = true, cached = false))
        // The process went to the cached list (TRIM_MEMORY_BACKGROUND and up).
        assertEquals(NativeImageCacheTrim.EVICT, nativeImageCacheTrim(critical = false, hidden = true, cached = true))
        // Critical pressure, shown or hidden.
        assertEquals(NativeImageCacheTrim.EVICT, nativeImageCacheTrim(critical = true, hidden = false, cached = false))
        assertEquals(NativeImageCacheTrim.EVICT, nativeImageCacheTrim(critical = true, hidden = true, cached = true))
        // A trim while the app is shown.
        assertEquals(NativeImageCacheTrim.HALVE, nativeImageCacheTrim(critical = false, hidden = false, cached = false))
    }

    @Test
    fun largePhotosWeighTwiceInTheMemoryCache() {
        // A feed photo at screen width (1080x1350) holds at most half the budget.
        assertEquals(2 * 1080 * 1350 * 4, nativeImageCacheWeight(1080 * 1350 * 4, 1080L * 1350))
        // Avatars and grid thumbnails keep their own size.
        assertEquals(360 * 450 * 4, nativeImageCacheWeight(360 * 450 * 4, 360L * 450))
        assertEquals(Int.MAX_VALUE, nativeImageCacheWeight(Int.MAX_VALUE, LARGE_IMAGE_PIXELS))
    }

    @Test
    fun containDecodesToTheFittedSize() {
        // A 1600x2000 portrait photo contained in a 1080x1466 box shows at
        // 1080x1350: cover kept 1173x1466 (18% more pixels).
        val cover = nativeImageDecodePlan(1600, 2000, 1080, 1466, IMAGE_RESIZE_AUTO, 1f)
        val contain = nativeImageDecodePlan(1600, 2000, 1080, 1466, IMAGE_RESIZE_AUTO, 1f, contain = true)
        assertEquals(1173 to 1466, cover.width to cover.height)
        assertEquals(1080 to 1350, contain.width to contain.height)
    }
}
