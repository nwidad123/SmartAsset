"""Run with the query dependencies installed. No Google account needed."""
import sys
from pathlib import Path
import unittest
from unittest.mock import Mock
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'cloud'/'search'))
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'cloud'/'worker'))
from query import query

class QueryTest(unittest.TestCase):
    def test_embeddings(self):
        for mime,n in [('text/plain',768),('text/plain',1408),('image/jpeg',1408),('image/png',1408)]:
            client=Mock()
            embed=client.models.embed_content
            embed.return_value.embeddings=[Mock(values=[1.0]*n)]
            self.assertEqual(len(query(client,mime,b'example',n)),n)
            args=embed.call_args.kwargs
            self.assertEqual(args['config'].output_dimensionality,n)
            if mime.startswith('image'):
                self.assertEqual(args['contents'][0].inline_data.mime_type,mime)
            else:
                self.assertEqual(args['contents'],'example')
            embed.return_value.embeddings=[Mock(values=[0.0]*n)]
            with self.assertRaises(ValueError):
                query(client,mime,b'example',n)

if __name__=='__main__':
    unittest.main()
