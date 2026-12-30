/** Stock kept in small units, told in the packing it is bought in: 2665 PCS at 100 a packet is "26 PKT + 65 PCS". */
export const packStock = (quantity, pack, unit = 'PCS') => {
    const size = Number(pack?.size || 0);
    const total = Math.round(Number(quantity || 0) * 1000) / 1000;
    if (size <= 1 || !total) return '';
    const whole = Math.floor((Math.abs(total) + 0.0005) / size);
    const loose = Math.max(0, Math.round((Math.abs(total) - whole * size) * 1000) / 1000);
    const parts = [whole ? `${whole} ${pack.code}` : '', loose ? `${loose} ${unit}` : ''].filter(Boolean);
    return whole ? (total < 0 ? `- (${parts.join(' + ')})` : parts.join(' + ')) : '';
};
