export function planningEvidencePicker({ maxFiles = 20 } = {}) {
    return {
        maxFiles,
        files: [],
        error: '',
        choose(event) {
            const candidates = [...this.files];
            for (const file of Array.from(event.target.files || [])) {
                if (!candidates.some(existing => existing.name === file.name && existing.size === file.size && existing.lastModified === file.lastModified)) {
                    candidates.push(file);
                }
            }
            const invalid = candidates.some(file => !/\.(jpe?g|png|webp)$/i.test(file.name) || file.size > 10 * 1024 * 1024);
            if (invalid || candidates.length > this.maxFiles || candidates.reduce((sum, file) => sum + file.size, 0) > 32 * 1024 * 1024) {
                this.error = `Choose up to ${this.maxFiles} JPEG, PNG or WebP images, at most 10 MB each and 32 MB combined. Your previous selection is kept.`;
            } else {
                this.files = candidates;
                this.error = '';
            }
            this.sync();
        },
        remove(index) {
            this.files.splice(index, 1);
            this.error = '';
            this.sync();
        },
        sync() {
            const transfer = new DataTransfer();
            this.files.forEach(file => transfer.items.add(file));
            this.$refs.input.files = transfer.files;
        },
    };
}
