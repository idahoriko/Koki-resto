/**
 * Shrinks a camera photo to at most `max` px on its long side as JPEG, so a delivery note or waste photo is a few
 * hundred KB instead of several MB on the outlet's mobile data. Falls back to the original file when the
 * browser cannot decode it (the server still checks it is an image).
 */
export async function shrinkPhoto(file: File, max = 1600, quality = 0.8): Promise<File> {
    if (!file.type.startsWith('image/') || typeof createImageBitmap !== 'function') return file;

    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, max / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d')?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();

        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
        return blob ? new File([blob], 'foto.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
}
