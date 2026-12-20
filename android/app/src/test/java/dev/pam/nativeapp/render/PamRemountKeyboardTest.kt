package dev.pam.nativeapp.render

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The focused input's keyboard across a burst of configuration changes (push-in/pam-team#921). */
class PamRemountKeyboardTest {
    private val input = 7L

    @Test fun aKeyboardUpOrHiddenByTheHoldComesBackWithTheRebuiltInput() {
        assertTrue(remountKeyboardWanted(imeVisible = true, hiddenUnderHold = false, heldKeyboardInput = 0L, input = input))
        assertTrue(remountKeyboardWanted(imeVisible = false, hiddenUnderHold = true, heldKeyboardInput = 0L, input = input))
    }

    @Test fun theSecondChangeOfATabletBurstStillKnowsTheKeyboardWasOpen() {
        // The size change found the keyboard up and asked it back for input
        // 7; the density change runs before the IME is up again, after its
        // first inset already cleared the hidden-under-hold mark (#921 on
        // main 8caca645: show at 21.318, the capture right after).
        assertTrue(remountKeyboardWanted(imeVisible = false, hiddenUnderHold = false, heldKeyboardInput = input, input = input))
    }

    @Test fun aKeyboardClosedOrHeldForAnotherInputIsNotReopened() {
        // The user closed it (the hold forgets the input) or never opened it.
        assertFalse(remountKeyboardWanted(imeVisible = false, hiddenUnderHold = false, heldKeyboardInput = 0L, input = input))
        // The hold brings back another input's keyboard.
        assertFalse(remountKeyboardWanted(imeVisible = false, hiddenUnderHold = false, heldKeyboardInput = 9L, input = input))
        // No focused input.
        assertFalse(remountKeyboardWanted(imeVisible = false, hiddenUnderHold = false, heldKeyboardInput = 0L, input = 0L))
    }

    @Test fun aStaleRestoreLeavesTheNewerRemountsHandoffAlone() {
        // The size change's remount (generation 1) is still retrying the
        // focus when the density change's remount (generation 2) sets the
        // handoff for the editor it rebuilds for the same node: the old
        // restore must not end it, or the new one gives up and the rebuilt
        // input gets neither silent focus nor keyboard.
        assertFalse(staleRestoreEndsHandoff(generation = 1, currentGeneration = 2, handoff = input, input = input))
        // Its own remount: the editor went away (PHP removed it), the
        // handoff ends with it.
        assertTrue(staleRestoreEndsHandoff(generation = 2, currentGeneration = 2, handoff = input, input = input))
        // Nothing to end.
        assertFalse(staleRestoreEndsHandoff(generation = 2, currentGeneration = 2, handoff = 0L, input = input))
        assertFalse(staleRestoreEndsHandoff(generation = 2, currentGeneration = 2, handoff = 9L, input = input))
    }
}
