"""One short-lived query per authenticated search. Input on stdin only."""
import json
import math
import os
import sys
from google import genai
from google.genai import types

def query(client, mime, data, size):
    if mime == 'text/plain':
        content = data.decode('utf-8')
    elif mime in ('image/jpeg', 'image/png') and size == 1408:
        content = [types.Part.from_bytes(data=data, mime_type=mime)]
    else:
        raise ValueError('Unsupported query')
    from ai_errors import call
    result = call('search_'+str(size),client.models.embed_content,model='gemini-embedding-2', contents=content,
        config=types.EmbedContentConfig(output_dimensionality=size))
    vector = result.embeddings[0].values
    if len(vector) != size or not all(map(math.isfinite, vector)) or not any(vector):
        raise ValueError('Invalid vector')
    return vector

if __name__ == '__main__':
    try:
        options = types.HttpOptions(timeout=25000, retry_options=types.HttpRetryOptions(attempts=1))
        with genai.Client(vertexai=True, project=os.environ['GOOGLE_CLOUD_PROJECT'],
                          location='global', http_options=options) as client:
            print(json.dumps(query(client, sys.argv[1], sys.stdin.buffer.read(), int(sys.argv[2]))))
    except Exception as exc:
        code = getattr(exc, 'code', None)
        print('Query failed', type(exc).__name__, code, file=sys.stderr)
        sys.exit(42 if code == 429 else 1)
