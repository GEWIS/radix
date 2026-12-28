import type {
    ApiPhotosAlbumPhotosPath,
    ApiPhotosAlbumPhotosQuery,
    ApiPhotosAlbumPhotosStatus200,
    ApiPhotosAlbumPath,
    ApiPhotosAlbumStatus200,
    ApiPhotosAlbumsQuery,
    ApiPhotosAlbumsStatus200,
    ApiPhotosPhotoOfTheWeekStatus200,
    GetAlbumCoverPath,
    GetPhotoImagePath,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    BinaryResponse,
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from '../types.js';
import { pathSegment } from './segment.js';

export interface PhotoAlbumsResource {
    list(
        params?: ApiPhotosAlbumsQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiPhotosAlbumsStatus200>>>;
    iterate(
        params?: ApiPhotosAlbumsQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiPhotosAlbumsStatus200>, void, void>;
    get(
        id: ApiPhotosAlbumPath['id'],
        options?: CallOptions,
    ): Promise<DataOf<ApiPhotosAlbumStatus200>>;
    photos(
        id: ApiPhotosAlbumPhotosPath['id'],
        params?: ApiPhotosAlbumPhotosQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiPhotosAlbumPhotosStatus200>>>;
    photosIterate(
        id: ApiPhotosAlbumPhotosPath['id'],
        params?: ApiPhotosAlbumPhotosQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiPhotosAlbumPhotosStatus200>, void, void>;
}

export interface PhotosResource {
    albums: PhotoAlbumsResource;
    photoOfTheWeek(options?: CallOptions): Promise<DataOf<ApiPhotosPhotoOfTheWeekStatus200>>;
    image(
        id: GetPhotoImagePath['id'],
        variant: GetPhotoImagePath['variant'],
        options?: CallOptions,
    ): Promise<BinaryResponse>;
    cover(
        id: GetAlbumCoverPath['id'],
        variant: GetAlbumCoverPath['variant'],
        options?: CallOptions,
    ): Promise<BinaryResponse>;
}

export function createPhotosResource(transport: RadixTransport): PhotosResource {
    return {
        albums: {
            list: (params, options) => transport.collection<ApiPhotosAlbumsStatus200>('/api/photos/albums', params, options),
            iterate: (params, options) => transport.iterate<ApiPhotosAlbumsStatus200>('/api/photos/albums', params, options),
            get: (id, options) => transport.single<ApiPhotosAlbumStatus200>(
                `/api/photos/albums/${pathSegment(id)}`,
                options,
            ),
            photos: (id, params, options) => transport.collection<ApiPhotosAlbumPhotosStatus200>(
                `/api/photos/albums/${pathSegment(id)}/photos`,
                params,
                options,
            ),
            photosIterate: (id, params, options) => transport.iterate<ApiPhotosAlbumPhotosStatus200>(
                `/api/photos/albums/${pathSegment(id)}/photos`,
                params,
                options,
            ),
        },
        photoOfTheWeek: (options) => transport.single<ApiPhotosPhotoOfTheWeekStatus200>(
            '/api/photos/photo-of-the-week',
            options,
        ),
        image: (id, variant, options) => transport.binary(
            `/api/photos/${pathSegment(id)}/image/${pathSegment(variant)}`,
            options,
        ),
        cover: (id, variant, options) => transport.binary(
            `/api/photos/albums/${pathSegment(id)}/cover/${pathSegment(variant)}`,
            options,
        ),
    };
}
