<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import axios from 'axios';

defineProps({ categories: Array });

const form = useForm({
    title: '',
    excerpt: '',
    body: '',
    featured_image: null,
    categories: [],
});

const preview = ref(null);

// Pictures for inside the post: each uploads straight away and is placed in the
// text, at the cursor, as ![name](address). The server turns that into an image.
const bodyBox = ref(null);
const inserted = ref([]);
const uploading = ref(0);
const imageError = ref('');

const insertAtCursor = (snippet) => {
    const box = bodyBox.value;
    const text = form.body || '';
    const start = box ? box.selectionStart : text.length;
    const end = box ? box.selectionEnd : text.length;
    const before = text.slice(0, start);
    const after = text.slice(end);
    form.body = `${before}${before && !before.endsWith('\n\n') ? '\n\n' : ''}${snippet}\n\n${after}`;
};

const handleBodyImages = async (e) => {
    imageError.value = '';
    const files = Array.from(e.target.files || []).slice(0, 20);
    e.target.value = '';
    for (const file of files) {
        const data = new FormData();
        data.append('image', file);
        uploading.value++;
        try {
            const { data: res } = await axios.post(route('blog.images'), data);
            const name = file.name.replace(/\.[^.]+$/, '').replace(/[\[\]()]/g, '');
            insertAtCursor(`![${name}](${res.url})`);
            inserted.value.push({ url: res.url, name: file.name });
        } catch (err) {
            imageError.value = err.response?.data?.errors?.image?.[0] || `Could not upload ${file.name}.`;
        } finally {
            uploading.value--;
        }
    }
};

const handleImageChange = (e) => {
    const file = e.target.files[0] || null;
    form.featured_image = file;
    preview.value = file ? URL.createObjectURL(file) : null;
};

const submit = () => {
    form.post(route('blog.store'), {
        forceFormData: true,
        onSuccess: () => { form.reset(); preview.value = null; inserted.value = []; },
    });
};
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head title="Write Blog Post" />
        <template #header><h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Write Blog Post</h2></template>
        <div class="py-12">
            <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-6">
                    <form @submit.prevent="submit" class="space-y-6">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Title</label>
                            <input v-model="form.title" type="text" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm dark:bg-gray-700" required />
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Excerpt</label>
                            <textarea v-model="form.excerpt" rows="2" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm dark:bg-gray-700"></textarea>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Featured image <span class="text-gray-400 font-normal">(optional)</span></label>
                            <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" @change="handleImageChange"
                                class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-accent-50 file:text-accent-700 hover:file:bg-accent-100" />
                            <p class="mt-1 text-xs text-gray-400">Shown at the top of your post and in link previews. JPG, PNG, WebP or GIF, up to 5 MB.</p>
                            <img v-if="preview" :src="preview" class="mt-3 h-40 w-full object-cover rounded-lg" />
                            <p v-if="form.errors.featured_image" class="mt-1 text-xs text-red-500">{{ form.errors.featured_image }}</p>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Categories</label>
                            <div class="mt-1 flex flex-wrap gap-2">
                                <label v-for="cat in categories" :key="cat.id" class="inline-flex items-center gap-1 text-sm">
                                    <input type="checkbox" :value="cat.id" v-model="form.categories" class="rounded border-gray-300 text-accent-500" />
                                    {{ cat.name }}
                                </label>
                            </div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Body</label>
                            <textarea ref="bodyBox" v-model="form.body" rows="15" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm dark:bg-gray-700" required></textarea>
                            <p class="mt-1 text-xs text-gray-400">Leave a blank line between paragraphs.</p>
                            <div class="mt-3">
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">Add pictures to the post</label>
                                <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/gif" @change="handleBodyImages"
                                    class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-accent-50 file:text-accent-700 hover:file:bg-accent-100" />
                                <p class="mt-1 text-xs text-gray-400">Pick as many as you like. Each one is placed in the text where your cursor is; move or delete the <code>![…](…)</code> line to rearrange. Up to 5 MB each.</p>
                                <p v-if="uploading" class="mt-1 text-xs text-accent-600">Uploading {{ uploading }} picture(s)…</p>
                                <p v-if="imageError" class="mt-1 text-xs text-red-500">{{ imageError }}</p>
                                <div v-if="inserted.length" class="mt-2 flex flex-wrap gap-2">
                                    <img v-for="img in inserted" :key="img.url" :src="img.url" :alt="img.name" class="h-16 w-16 object-cover rounded" />
                                </div>
                            </div>
                        </div>
                        <button type="submit" class="bg-accent-500 hover:bg-accent-600 text-white font-medium px-6 py-2 rounded" :disabled="form.processing">Submit for Review</button>
                    </form>
                </div>
            </div>
        </div>
    </AuthLayout>
</template>
