/** Original outline geometry in the same 24px view box as the icon library. */
const collections = [
    ['Geometry', [
        ['Trapezoid','M7 5h10l5 14H2Z'],
        ['Parallelogram','M7 5h15l-5 14H2Z'],
        ['Kite','M12 2l8 8-8 12-8-12Z'],
        ['Heptagon','M12 2l8 4 2 8-6 7H8l-6-7 2-8Z'],
        ['Decagon','M9 2h6l5 4 2 6-2 6-5 4H9l-5-4-2-6 2-6Z'],
        ['Semicircle','M2 17a10 10 0 0 1 20 0Z'],
        ['Quarter circle','M3 21V3a18 18 0 0 1 18 18Z'],
        ['Ring','M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20ZM12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10Z'],
        ['Capsule','M7 5h10a7 7 0 0 1 0 14H7A7 7 0 1 1 7 5Z'],
        ['Rounded square','M8 3h8a5 5 0 0 1 5 5v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8a5 5 0 0 1 5-5Z'],
        ['Inverted triangle','M2 4h20L12 21Z'],
        ['Cross','M9 2h6v7h7v6h-7v7H9v-7H2V9h7Z'],
    ]],
    ['Flowchart', [
        ['Process','M2 5h20v14H2Z'],
        ['Decision','M12 2l10 10-10 10L2 12Z'],
        ['Subprocess','M2 5h20v14H2ZM6 5v14M18 5v14'],
        ['Document shape','M3 3h18v16c-5 5-10-5-18 1Z'],
        ['Manual input','M3 8l18-4v15H3Z'],
        ['Preparation','M6 4h12l4 8-4 8H6l-4-8Z'],
        ['Data storage','M4 6c0-5 16-5 16 0v12c0 5-16 5-16 0ZM4 6c0 5 16 5 16 0'],
        ['Delay','M3 5h9a7 7 0 1 1 0 14H3Z'],
        ['Connector elbow','M3 3v11a4 4 0 0 0 4 4h14m-5-5 5 5-5 5'],
        ['Off-page connector','M4 3h16v11l-8 7-8-7Z'],
    ]],
    ['Frames', [
        ['Inset frame','M2 3h20v18H2ZM5 6h14v12H5Z'],
        ['Oval frame','M12 3c6 0 10 4 10 9s-4 9-10 9S2 17 2 12s4-9 10-9Zm0 4c-4 0-6 2-6 5s2 5 6 5 6-2 6-5-2-5-6-5Z'],
        ['Corner frame','M9 3H3v6m12-6h6v6M3 15v6h6m12-6v6h-6'],
        ['Split frame','M3 3h18v18H3ZM12 3v18'],
        ['Stacked frame','M6 3h15v15M3 6h15v15H3Z'],
        ['Side brackets','M8 3H4v18h4m8-18h4v18h-4'],
        ['Decorative rule','M2 12h6l4-4 4 4h6m-14 0 4 4 4-4'],
        ['Film frame','M2 4h20v16H2ZM5 4v16m14-16v16M2 8h3m14 0h3M2 16h3m14 0h3'],
    ]],
    ['Decorations', [
        ['Ribbon','M5 3h14v18l-7-4-7 4Z'],
        ['Banner ribbon','M2 6h20l-4 6 4 6H2l4-6Z'],
        ['Burst','M12 2l2 6 6-3-3 6 5 2-6 2 2 6-5-4-4 5-1-6-6 1 4-5-4-5 6 1Z'],
        ['Four-point sparkle','M12 2l2.5 7.5L22 12l-7.5 2.5L12 22l-2.5-7.5L2 12l7.5-2.5Z'],
        ['Eight-point star','M12 2l1.8 6.2L19 5l-3.2 5.2L22 12l-6.2 1.8L19 19l-5.2-3.2L12 22l-1.8-6.2L5 19l3.2-5.2L2 12l6.2-1.8L5 5l5.2 3.2Z'],
        ['Scalloped badge','M12 3c2-2 5-1 6 2 3 0 5 3 3 6 2 2 1 6-2 7-1 3-5 4-7 2-2 2-6 1-7-2-3-1-4-5-2-7-2-3 0-6 3-6 1-3 4-4 6-2Z'],
        ['Shield outline','M12 2l8 4v5c0 5-3 8-8 11-5-3-8-6-8-11V6Z'],
        ['Pennant','M3 21V3l18 7-18 7'],
        ['Ticket outline','M2 6h20v4a2 2 0 0 0 0 4v4H2v-4a2 2 0 0 0 0-4ZM16 8v2m0 4v2'],
        ['Speech bubble','M3 4h18v13H10l-5 4v-4H3Z'],
        ['Thought bubble','M5 15a4 4 0 0 1 1-7 5 5 0 0 1 9-2 4 4 0 1 1 3 8H9m-3 4h.01M3 21h.01'],
        ['Lightning bolt','M13 2 4 14h7l-1 8 10-12h-7Z'],
    ]],
];

export const shapeCollections = collections.flatMap(([category, entries]) =>
    entries.map(([name,d]) => ({name,category,icon:[['path',{d}]]}))
);
