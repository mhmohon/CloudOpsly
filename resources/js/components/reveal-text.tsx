/**
 * Text that the page entrance reveals letter by letter. Screen readers read a plain copy;
 * the letters are hidden from them. Words never break across lines.
 */
export function RevealText({ text }: Readonly<{ text: string }>) {
    const words = text.split(/(\s+)/);

    return (
        <>
            <span className="sr-only">{text}</span>
            {words.map((word, i) =>
                /^\s+$/.test(word) ? (
                    <span key={i} aria-hidden>
                        {word}
                    </span>
                ) : (
                    <span key={i} className="reveal-word" aria-hidden>
                        {Array.from(word).map((char, j) => (
                            <span key={j} className="reveal-char">
                                {char}
                            </span>
                        ))}
                    </span>
                ),
            )}
        </>
    );
}
