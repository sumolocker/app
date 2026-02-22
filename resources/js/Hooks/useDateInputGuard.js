import { useState, useRef, useCallback } from "react";

/**
 * Guard for native <input type="date"> impossible-date handling.
 *
 * Problem: when a user types an impossible date (e.g. Feb 31) into a
 * native date input, the browser silently clears `value` to "" on blur.
 * React sees no state change (it was already ""), so no feedback is shown.
 *
 * This hook detects the "typed then cleared" pattern:
 *   - `cleared` is true when the user typed something (onKeyDown fired)
 *     but the input's value was empty on blur — meaning the browser
 *     rejected the date. Use this to show a warning pill.
 *   - `inputKey` is a counter used as the input's `key` prop. When
 *     `reset()` is called, it increments, forcing React to destroy and
 *     recreate the DOM element. This clears the browser's stale visual
 *     segment state (e.g. "31/02/____") that persists even when value="".
 *
 * Usage:
 *   const guard = useDateInputGuard(serverProp ?? "");
 *
 *   <input
 *       key={guard.inputKey}
 *       type="date"
 *       value={guard.value}
 *       {...guard.inputProps}
 *       onKeyDown={(e) => {
 *           guard.inputProps.onKeyDown(e);   // must call for detection
 *           if (e.key === "Enter") apply();  // page-specific action
 *       }}
 *   />
 *
 *   {guard.cleared && <WarningPill>Invalid date...</WarningPill>}
 *
 * Spread `inputProps` first, then override `onKeyDown` to add Enter
 * handling while preserving the hook's keystroke tracking.
 */
export default function useDateInputGuard(initialValue = "") {
    const [value, setValue] = useState(initialValue);
    const [cleared, setCleared] = useState(false);
    const [inputKey, setInputKey] = useState(0);
    const typed = useRef(false);

    const onFocus = useCallback(() => {
        typed.current = false;
    }, []);

    const onKeyDown = useCallback((e) => {
        if (e.key !== "Enter") typed.current = true;
    }, []);

    const onChange = useCallback((e) => {
        setCleared(false);
        setValue(e.target.value);
    }, []);

    const onBlur = useCallback((e) => {
        if (typed.current && !e.target.value) setCleared(true);
        typed.current = false;
    }, []);

    const reset = useCallback(() => {
        setValue("");
        setCleared(false);
        typed.current = false;
        setInputKey((k) => k + 1);
    }, []);

    return {
        value,
        setValue,
        cleared,
        inputKey,
        reset,
        inputProps: { onFocus, onKeyDown, onChange, onBlur },
    };
}
